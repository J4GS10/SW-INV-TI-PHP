<?php

declare(strict_types=1);

namespace App\Controller;

use App\BackupReplica\ReplicaOverview;
use App\Config\Ajustes;
use App\Correo\CorreoEnCola;
use App\Correo\Infrastructure\ColaCorreos;
use App\Dominio\Roles;
use App\Integracion\FuenteIntegracion;
use App\Operations\Ports\ResourceReadingStore;
use App\Seguridad\Autenticado;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The state of the installation for the system administrator: backups, disk, database and mail. Read-only, with no
 * business data, paths or secrets; services and their use of the server come from /gov/ha.
 */
#[Route('/api/v1/gov/system-status')]
#[Autenticado(roles: [Roles::SUPER_ADMIN])]
final readonly class SystemStatusController
{
    public function __construct(
        private ResourceReadingStore $readings,
        private ColaCorreos $mail,
        private FuenteIntegracion $integration,
        private ReplicaOverview $replica,
    ) {
    }

    #[Route('', methods: ['GET'])]
    public function show(): JsonResponse
    {
        $queue = $this->mail->conteosPorEstado();

        return new JsonResponse([
            'version' => Ajustes::version(),
            'reading' => $this->readings->last()?->toArray(),
            'replica' => $this->replica->build(time())['state'],
            'mail' => [
                'configured' => $this->integration->obtener()->correo->lista(),
                'pending' => $queue[CorreoEnCola::PENDIENTE] ?? 0,
                'failed' => $queue[CorreoEnCola::FALLIDO] ?? 0,
            ],
        ]);
    }
}
