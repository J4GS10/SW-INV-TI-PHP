<?php

declare(strict_types=1);

namespace App\Controller;

use App\Crud\Campo;
use App\DataQuality\Application\DataQuality;
use App\Dominio\Roles;
use App\Http\ClienteHttp;
use App\Http\Peticion;
use App\Seguridad\Autenticado;
use App\Seguridad\UsuarioActual;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** What is left to put in order, for whoever can do it: Purchasing, its suppliers; IT, the rest; technicians, their sites. */
#[Route('/api/v1/data-quality')]
#[Autenticado(roles: [Roles::ADMIN_TI, Roles::TECNICO, Roles::COMPRAS])]
final readonly class DataQualityController
{
    public function __construct(private DataQuality $quality, private UsuarioActual $current)
    {
    }

    #[Route('', methods: ['GET'])]
    public function show(): JsonResponse
    {
        return new JsonResponse($this->quality->forRole($this->current->usuario()->rol));
    }

    /** «Son distintos»: the two names look alike, but they are two records. */
    #[Route('/distinct', methods: ['POST'])]
    #[Autenticado(roles: Roles::ESCRITURA_COMPRAS)]
    public function markDistinct(Request $request): Response
    {
        $this->quality->markDistinct(...$this->pair($request));

        return new Response(status: 204);
    }

    /** Shows the pair again. */
    #[Route('/distinct/restore', methods: ['POST'])]
    #[Autenticado(roles: Roles::ESCRITURA_COMPRAS)]
    public function restore(Request $request): Response
    {
        $this->quality->restore(...$this->pair($request));

        return new Response(status: 204);
    }

    /** @return array{0: string, 1: string, 2: string, 3: string, 4: string, 5: ?string} */
    private function pair(Request $request): array
    {
        $input = Peticion::json($request);
        [, $kind] = $input->campo(Campo::texto('kind', true, 1, 20), true);
        [, $one] = $input->campo(Campo::texto('one', true, 1, 36), true);
        [, $other] = $input->campo(Campo::texto('other', true, 1, 36), true);
        $input->validar();
        $user = $this->current->usuario();

        return [(string) $kind, (string) $one, (string) $other, $user->rol, $user->id, ClienteHttp::ip($request)];
    }
}
