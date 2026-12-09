<?php

declare(strict_types=1);

namespace App\Controller;

use App\Db\Transaccion;
use App\Dominio\Reloj;
use App\Dominio\Roles;
use App\HighAvailability\ChangeHaPlan;
use App\HighAvailability\HaAgentUnavailable;
use App\HighAvailability\HaNotEnoughResources;
use App\HighAvailability\HaOverview;
use App\HighAvailability\HaPlan;
use App\Http\ClienteHttp;
use App\Http\ErrorApi;
use App\Http\Limite;
use App\Http\Peticion;
use App\Realtime\UpdatePublisher;
use App\Repositorio\GobiernoRepositorio;
use App\Repositorio\UsuarioRepositorio;
use App\Seguridad\Autenticado;
use App\Seguridad\BloqueoCuenta;
use App\Seguridad\Contrasenas;
use App\Seguridad\UsuarioActual;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * High availability on this server, managed by the system administrator: how many copies of the API
 * and the frontend run, and the live state of every container. The ha_agente container applies it.
 */
#[Route('/api/v1/gov/ha')]
#[Autenticado(roles: [Roles::SUPER_ADMIN])]
final readonly class HighAvailabilityController
{
    public function __construct(
        private HaOverview $overview,
        private ChangeHaPlan $changePlan,
        private UsuarioActual $currentUser,
        private BloqueoCuenta $lockout,
        private UsuarioRepositorio $users,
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

    /** Body: {"copies": 1-4, "password": "<the administrator's own>"}; a wrong password counts towards the lockout. */
    #[Route('', methods: ['POST'])]
    #[Limite('5/minute')]
    public function change(Request $request): JsonResponse
    {
        $input = Peticion::json($request);
        $copies = $input->crudo('copies');
        if (!\is_int($copies) || $copies < HaPlan::MIN_COPIES || $copies > HaPlan::MAX_COPIES) {
            $input->errorDeValor('copies', 'out_of_range', $copies);
        }
        $password = $input->texto('password', min: 1);
        $input->validar();

        $user = $this->currentUser->usuario();
        [$ip, $agent] = [ClienteHttp::ip($request), ClienteHttp::userAgent($request)];
        if (null === $user->passwordHash || !Contrasenas::verificar((string) $password, $user->passwordHash)) {
            $this->transaction->ejecutar(function () use ($user, $ip, $agent): void {
                if ($this->lockout->registrarFallo($user, Reloj::ahora(), $ip)) {
                    $this->audit->registrarAuditoria('ACCOUNT_LOCKED', 'INV_USUARIO', [
                        'username' => $user->username, 'origen' => 'ha_change', 'intentos' => $user->intentosFallidos,
                        ...$this->lockout->detalle($user, $ip),
                    ], $user->id, $ip, $agent);
                }
                $this->users->guardarEstadoAcceso($user);
            });
            throw new ErrorApi(400, 'INCORRECT_CURRENT_PASSWORD');
        }

        try {
            /** @var int $copies */
            $plan = $this->changePlan->execute($copies, time());
        } catch (HaAgentUnavailable) {
            throw new ErrorApi(409, 'HA_AGENT_UNAVAILABLE');
        } catch (HaNotEnoughResources) {
            throw new ErrorApi(409, 'HA_NOT_ENOUGH_RESOURCES');
        }
        $this->transaction->ejecutar(fn () => $this->audit->registrarAuditoria('HA_PLAN_CHANGED', 'SYS_CONFIGURACION',
            ['copies' => $plan->copies, 'request' => $plan->requestId], $user->id, $ip, $agent));
        $this->updates->changed('gov/ha');

        return new JsonResponse($this->overview->build(time()), 202);
    }
}
