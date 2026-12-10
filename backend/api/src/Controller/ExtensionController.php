<?php

declare(strict_types=1);

namespace App\Controller;

use App\Crud\Campo;
use App\Dominio\Ident;
use App\Dominio\Roles;
use App\Http\ClienteHttp;
use App\Http\Peticion;
use App\Http\Versioned;
use App\Seguridad\Autenticado;
use App\Seguridad\UsuarioActual;
use App\Telephony\Application\Extensions;
use App\Validacion\Entrada;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/** The internal phone directory: every business role consults it; IT keeps it. */
#[Route('/api/v1/extensions', requirements: ['id' => '\d+'])]
#[Autenticado(roles: Roles::APP)]
final readonly class ExtensionController
{
    public function __construct(private Extensions $extensions, private UsuarioActual $current)
    {
    }

    #[Route('', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $input = Peticion::consulta($request);
        [, $site] = $input->campo(Campo::entero('site_id', minimo: 1), false);
        [, $asset] = $input->campo(new Campo('asset_id', Campo::UUID), false);
        $inactive = $input->logico('inactive') ?? false;
        $input->validar();

        return new JsonResponse($this->extensions->list(null === $site ? null : (int) $site, null === $asset ? null : Ident::aHex((string) $asset), $inactive));
    }

    #[Route('', methods: ['POST'])]
    #[Autenticado(roles: Roles::OPERATIVO)]
    public function create(Request $request): JsonResponse
    {
        $input = Peticion::json($request);
        [, $site] = $input->campo(Campo::entero('site_id', minimo: 1), false);
        $data = self::data($input);

        return new JsonResponse($this->extensions->create(null === $site ? null : (int) $site, $data, $this->user(), ClienteHttp::ip($request)), 201);
    }

    /** Edits an extension or, with only `active`, deactivates or reactivates it. */
    #[Route('/{id}', methods: ['PATCH'])]
    #[Autenticado(roles: Roles::OPERATIVO)]
    #[Versioned('TEL_EXTENSION', 'EXT_EXTENSION')]
    public function update(int $id, Request $request): JsonResponse
    {
        $input = Peticion::json($request);
        if (!$input->tiene('number') && $input->tiene('active')) {
            $active = $input->logico('active');
            $input->validar();

            return new JsonResponse($this->extensions->setActive($id, true === $active, $this->user(), ClienteHttp::ip($request)));
        }

        return new JsonResponse($this->extensions->update($id, self::data($input), $this->user(), ClienteHttp::ip($request)));
    }

    #[Route('/{id}/history', methods: ['GET'])]
    public function history(int $id): JsonResponse
    {
        return new JsonResponse($this->extensions->history($id));
    }

    /** @return array{number: string, area_id: ?int, position: ?string, asset_id: ?string, notes: ?string} */
    private static function data(Entrada $input): array
    {
        [, $number] = $input->campo(Campo::texto('number', true, 2, 10), true);
        if (\is_string($number) && 1 !== preg_match('/^\d{2,10}$/D', $number)) {
            $input->errorDeValor('number', 'EXTENSION_NUMBER_INVALID', $number);
        }
        [, $area] = $input->campo(Campo::entero('area_id', minimo: 1), false);
        $position = $input->texto('position', max: 100, opcional: true);
        [, $asset] = $input->campo(new Campo('asset_id', Campo::UUID), false);
        $notes = $input->texto('notes', max: 200, opcional: true);
        $input->validar();
        $text = static fn (?string $v): ?string => '' === trim((string) $v) ? null : trim((string) $v);

        return ['number' => (string) $number, 'area_id' => null === $area ? null : (int) $area, 'position' => $text($position),
            'asset_id' => null === $asset ? null : Ident::aHex((string) $asset), 'notes' => $text($notes)];
    }

    private function user(): string
    {
        return $this->current->usuario()->id;
    }
}
