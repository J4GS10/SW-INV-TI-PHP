<?php

declare(strict_types=1);

namespace App\Controller;

use App\BackupReplica\Domain\NetworkDestination;
use App\BackupReplica\ReplicaOverview;
use App\BackupReplica\ReplicaStore;
use App\BackupReplica\RequestNetworkDestination;
use App\Db\Transaccion;
use App\Dominio\Roles;
use App\Http\ClienteHttp;
use App\Http\Limite;
use App\Http\Peticion;
use App\Realtime\UpdatePublisher;
use App\Repositorio\GobiernoRepositorio;
use App\Seguridad\Autenticado;
use App\Seguridad\PasswordConfirmation;
use App\Seguridad\UsuarioActual;
use App\Validacion\Entrada;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The network destination of the second copy of the backups, managed by the system administrator with their password.
 * The secret comes in and never goes out: changing anything asks for it again, so it cannot be sent to another server.
 */
#[Route('/api/v1/gov/backup-destination')]
#[Autenticado(roles: [Roles::SUPER_ADMIN])]
final readonly class BackupDestinationController
{
    public function __construct(
        private ReplicaOverview $overview,
        private ReplicaStore $store,
        private RequestNetworkDestination $request,
        private PasswordConfirmation $confirmation,
        private UsuarioActual $currentUser,
        private GobiernoRepositorio $audit,
        private Transaccion $transaction,
        private UpdatePublisher $updates,
    ) {
    }

    #[Route('', methods: ['GET'])]
    public function show(): JsonResponse
    {
        return new JsonResponse($this->overview->build(time()));
    }

    /** Body: {"destination": {"type": "sftp|smb|s3", …}, "password": "<the administrator's own>"}. The answer comes later, in `request`. */
    #[Route('', methods: ['PUT'])]
    #[Limite('5/minute')]
    public function change(Request $request): JsonResponse
    {
        $input = Peticion::json($request);
        $password = $input->texto('password', min: 1, max: 256);
        $fields = $input->objeto('destination', requerido: true);
        $destination = null === $fields ? null : self::destination($fields);
        if (null !== $fields) {
            $input->absorber($fields);
        }
        $input->validar();
        \assert(null !== $destination);

        [$user, $ip, $agent] = [$this->currentUser->usuario(), ClienteHttp::ip($request), ClienteHttp::userAgent($request)];
        $this->confirmation->demand($user, (string) $password, 'backup_destination', $ip, $agent);
        $id = $this->request->execute($destination, time());
        $this->transaction->ejecutar(fn () => $this->audit->registrarAuditoria('BACKUP_DESTINATION_CHANGED', 'SYS_CONFIGURACION',
            [...$destination->visible(), 'request' => $id], $user->id, $ip, $agent));
        $this->updates->changed('gov/backup-destination');

        return new JsonResponse($this->overview->build(time()), 202);
    }

    /** Body: {"password": "<the administrator's own>"}. What was already copied there stays. */
    #[Route('', methods: ['DELETE'])]
    #[Limite('5/minute')]
    public function remove(Request $request): JsonResponse
    {
        $input = Peticion::json($request);
        $password = $input->texto('password', min: 1, max: 256);
        $input->validar();

        [$user, $ip, $agent] = [$this->currentUser->usuario(), ClienteHttp::ip($request), ClienteHttp::userAgent($request)];
        $this->confirmation->demand($user, (string) $password, 'backup_destination', $ip, $agent);
        $previous = $this->store->current();
        $this->store->remove();
        $this->transaction->ejecutar(fn () => $this->audit->registrarAuditoria('BACKUP_DESTINATION_REMOVED', 'SYS_CONFIGURACION',
            $previous?->visible() ?? [], $user->id, $ip, $agent));
        $this->updates->changed('gov/backup-destination');

        return new JsonResponse($this->overview->build(time()));
    }

    private static function destination(Entrada $fields): ?NetworkDestination
    {
        $type = $fields->opcion('type', NetworkDestination::TYPES);
        if (null === $type) {
            if (!$fields->conErrores()) {
                $fields->texto('type'); // missing
            }

            return null;
        }
        $data = [];
        foreach (NetworkDestination::fieldsOf($type) as $field) {
            $value = $fields->crudo($field);
            $data[$field] = match (true) {
                'port' === $field => \is_int($value) || null === $value ? $value : 0,
                \is_string($value) => 'secret' === $field ? $value : trim($value),
                default => null,
            };
        }
        $problems = NetworkDestination::problems($type, $data);
        foreach ($problems as $field) {
            // The value is not repeated back: one of them is a password.
            $fields->errorDeValor($field, 'INVALID_DESTINATION_FIELD', null);
        }

        return [] === $problems ? NetworkDestination::from($type, $data) : null;
    }
}
