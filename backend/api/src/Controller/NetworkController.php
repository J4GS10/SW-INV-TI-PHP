<?php

declare(strict_types=1);

namespace App\Controller;

use App\Config\Ajustes;
use App\Crud\Campo;
use App\Dominio\ExtraFunction;
use App\Dominio\Roles;
use App\Http\ClienteHttp;
use App\Http\Peticion;
use App\Http\Versioned;
use App\Network\Application\NetworkInterfaces;
use App\Network\Application\NetworkRanges;
use App\Network\Domain\InterfaceData;
use App\Seguridad\Autenticado;
use App\Seguridad\UsuarioActual;
use App\Validacion\Entrada;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Network interfaces of the assets (IT registers them) and the ranges of each site (IT administrators define them). */
#[Route('/api/v1/network', requirements: ['id' => '\d+'])]
#[Autenticado(roles: Roles::LECTURA_INVENTARIO, functions: [ExtraFunction::ViewInventory])]
final readonly class NetworkController
{
    public function __construct(private NetworkInterfaces $interfaces, private NetworkRanges $ranges, private UsuarioActual $current, private Ajustes $settings)
    {
    }

    #[Route('/interfaces', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $input = Peticion::consulta($request);
        $search = $input->texto('q', max: 100, opcional: true);
        [, $site] = $input->campo(Campo::entero('site_id', minimo: 1), false);
        $input->validar();
        [$skip, $limit] = Peticion::paginacion($request, $this->settings->paginacionMaxima);

        return new JsonResponse($this->interfaces->page($search, null === $site ? null : (int) $site, $skip, $limit));
    }

    #[Route('/assets/{asset}/interfaces', methods: ['GET'])]
    public function ofAsset(Request $request): JsonResponse
    {
        return new JsonResponse($this->interfaces->ofAsset(Peticion::uuidDeRuta($request, 'asset')));
    }

    #[Route('/assets/{asset}/interfaces', methods: ['POST'])]
    #[Autenticado(roles: Roles::OPERATIVO)]
    public function add(Request $request): JsonResponse
    {
        $asset = Peticion::uuidDeRuta($request, 'asset');

        return new JsonResponse($this->interfaces->add($asset, self::interfaceData(Peticion::json($request)), $this->user(), ClienteHttp::ip($request)), 201);
    }

    #[Route('/interfaces/{id}', methods: ['PATCH'])]
    #[Autenticado(roles: Roles::OPERATIVO)]
    #[Versioned('NET_INTERFACE', 'NIC_INTERFACE')]
    public function update(int $id, Request $request): JsonResponse
    {
        return new JsonResponse($this->interfaces->update($id, self::interfaceData(Peticion::json($request)), $this->user(), ClienteHttp::ip($request)));
    }

    #[Route('/interfaces/{id}', methods: ['DELETE'])]
    #[Autenticado(roles: Roles::OPERATIVO)]
    public function remove(int $id, Request $request): Response
    {
        $this->interfaces->remove($id, $this->user(), ClienteHttp::ip($request));

        return new Response(null, 204);
    }

    #[Route('/ranges', methods: ['GET'])]
    public function ranges(Request $request): JsonResponse
    {
        $input = Peticion::consulta($request);
        [, $site] = $input->campo(Campo::entero('site_id', minimo: 1), false);
        $input->validar();

        return new JsonResponse($this->ranges->list(null === $site ? null : (int) $site));
    }

    #[Route('/ranges', methods: ['POST'])]
    #[Autenticado(roles: Roles::ADMIN)]
    public function createRange(Request $request): JsonResponse
    {
        $input = Peticion::json($request);
        [, $site] = $input->campo(Campo::entero('site_id', minimo: 1), false);
        $data = self::rangeData($input);

        return new JsonResponse($this->ranges->create(null === $site ? null : (int) $site, $data, $this->user(), ClienteHttp::ip($request)), 201);
    }

    #[Route('/ranges/{id}', methods: ['PATCH'])]
    #[Autenticado(roles: Roles::ADMIN)]
    #[Versioned('NET_RANGE', 'RNG_RANGE')]
    public function updateRange(int $id, Request $request): JsonResponse
    {
        return new JsonResponse($this->ranges->update($id, self::rangeData(Peticion::json($request)), $this->user(), ClienteHttp::ip($request)));
    }

    #[Route('/ranges/{id}', methods: ['DELETE'])]
    #[Autenticado(roles: Roles::ADMIN)]
    public function deleteRange(int $id, Request $request): Response
    {
        $this->ranges->delete($id, $this->user(), ClienteHttp::ip($request));

        return new Response(null, 204);
    }

    private static function interfaceData(Entrada $input): InterfaceData
    {
        $kind = $input->opcion('kind', InterfaceData::KINDS);
        $mac = $input->texto('mac', max: 40, opcional: true);
        $mode = $input->opcion('ip_mode', InterfaceData::IP_MODES);
        $address = $input->texto('ip', max: 45, opcional: true);
        $notes = $input->texto('notes', max: 200, opcional: true);
        $input->validar();

        return InterfaceData::of($kind ?? 'ETHERNET', $mac, $mode ?? InterfaceData::DHCP, $address, $notes);
    }

    /** @return array{name: string, cidr: string, vlan: ?int, notes: ?string} */
    private static function rangeData(Entrada $input): array
    {
        [, $name] = $input->campo(Campo::texto('name', true, 1, 80), true);
        [, $cidr] = $input->campo(Campo::texto('cidr', true, 1, 49), true);
        [, $vlan] = $input->campo(Campo::entero('vlan', minimo: 1, maximo: 4094), false);
        $notes = $input->texto('notes', max: 200, opcional: true);
        $input->validar();

        return ['name' => (string) $name, 'cidr' => (string) $cidr, 'vlan' => null === $vlan ? null : (int) $vlan, 'notes' => '' === trim((string) $notes) ? null : $notes];
    }

    private function user(): string
    {
        return $this->current->usuario()->id;
    }
}
