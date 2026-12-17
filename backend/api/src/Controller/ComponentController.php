<?php

declare(strict_types=1);

namespace App\Controller;

use App\Components\Application\ComponentCatalog;
use App\Crud\Campo;
use App\Dominio\ExtraFunction;
use App\Dominio\Roles;
use App\Http\ClienteHttp;
use App\Http\Peticion;
use App\Http\Versioned;
use App\Seguridad\Autenticado;
use App\Seguridad\UsuarioActual;
use App\Validacion\Entrada;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The master catalog of components. Whoever completes specifications (IT and technicians) picks from it and
 * adds what is missing while registering; IT administrators correct, deactivate and merge entries.
 */
#[Route('/api/v1/components', requirements: ['id' => '\d+'])]
#[Autenticado(roles: Roles::LECTURA_INVENTARIO, functions: [ExtraFunction::ViewInventory])]
final readonly class ComponentController
{
    public function __construct(private ComponentCatalog $catalog, private UsuarioActual $current)
    {
    }

    /** The specifications kept as a catalog. */
    #[Route('/types', methods: ['GET'])]
    public function types(): JsonResponse
    {
        return new JsonResponse($this->catalog->types());
    }

    #[Route('', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $input = Peticion::consulta($request);
        [, $type] = $input->campo(Campo::entero('specification_type', minimo: 1), false);
        $inactive = $input->logico('inactive') ?? false;
        $input->validar();

        return new JsonResponse($this->catalog->list(null === $type ? null : (int) $type, $inactive));
    }

    /** Adds a component; a second spelling of an existing one is refused with COMPONENT_ALREADY_EXISTS:<id>. */
    #[Route('', methods: ['POST'])]
    #[Autenticado(roles: Roles::OPERATIVO)]
    public function create(Request $request): JsonResponse
    {
        $input = Peticion::json($request);
        [, $type] = $input->campo(Campo::entero('specification_type', true, minimo: 1), true);
        $fields = self::fields($input);
        $input->validar();

        return new JsonResponse($this->catalog->create(['specification_type' => (int) $type, ...$fields], $this->user(), ClienteHttp::ip($request)), 201);
    }

    /** Corrects a component (its assets take the new name) or, with only `active`, deactivates or reactivates it. */
    #[Route('/{id}', methods: ['PATCH'])]
    #[Autenticado(roles: Roles::ADMIN)]
    #[Versioned('CAT_COMPONENT', 'CMP_COMPONENT')]
    public function update(int $id, Request $request): JsonResponse
    {
        $input = Peticion::json($request);
        if (!$input->tiene('manufacturer') && $input->tiene('active')) {
            $active = $input->logico('active');
            $input->validar();

            return new JsonResponse($this->catalog->setActive($id, true === $active, $this->user(), ClienteHttp::ip($request)));
        }
        $fields = self::fields($input);
        $input->validar();

        return new JsonResponse($this->catalog->update($id, $fields, $this->user(), ClienteHttp::ip($request)));
    }

    /** What would move if `{id}` were merged into `{into}`. */
    #[Route('/{id}/merge/{into}', requirements: ['into' => '\d+'], methods: ['GET'])]
    #[Autenticado(roles: Roles::ADMIN)]
    public function mergePreview(int $id, int $into): JsonResponse
    {
        return new JsonResponse($this->catalog->mergePreview($id, $into));
    }

    /** `{id}` is the same component as `into`: its assets move there and it stays inactive. */
    #[Route('/{id}/merge', methods: ['POST'])]
    #[Autenticado(roles: Roles::ADMIN)]
    public function merge(int $id, Request $request): JsonResponse
    {
        $input = Peticion::json($request);
        [, $into] = $input->campo(Campo::entero('into', true, minimo: 1), true);
        $input->validar();

        return new JsonResponse($this->catalog->merge($id, (int) $into, $this->user(), ClienteHttp::ip($request)));
    }

    /** Assets and people per component, at the level asked: manufacturer, family, generation or model. */
    #[Route('/usage', methods: ['GET'])]
    public function usage(Request $request): JsonResponse
    {
        $input = Peticion::consulta($request);
        [, $type] = $input->campo(Campo::entero('specification_type', true, minimo: 1), true);
        $level = $input->opcion('level', ComponentCatalog::LEVELS) ?? 'family';
        [, $site] = $input->campo(Campo::entero('site_id', minimo: 1), false);
        $input->validar();

        return new JsonResponse($this->catalog->usage((int) $type, $level, null === $site ? null : (int) $site));
    }

    /** @return array{manufacturer: string, family: string, generation: ?string, model: ?string} */
    private static function fields(Entrada $input): array
    {
        [, $maker] = $input->campo(Campo::texto('manufacturer', true, 1, 60), true);
        [, $family] = $input->campo(Campo::texto('family', true, 1, 60), true);
        [, $generation] = $input->campo(Campo::texto('generation', false, 0, 40), false);
        [, $model] = $input->campo(Campo::texto('model', false, 0, 80), false);

        return ['manufacturer' => (string) $maker, 'family' => (string) $family,
            'generation' => null === $generation ? null : (string) $generation, 'model' => null === $model ? null : (string) $model];
    }

    private function user(): string
    {
        return $this->current->usuario()->id;
    }
}
