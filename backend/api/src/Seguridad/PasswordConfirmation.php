<?php

declare(strict_types=1);

namespace App\Seguridad;

use App\Db\Transaccion;
use App\Dominio\ErrorDominio;
use App\Dominio\Reloj;
use App\Dominio\Usuario;
use App\Repositorio\GobiernoRepositorio;
use App\Repositorio\UsuarioRepositorio;

/** Asks the person in front of the screen for their own password before a delicate change; a wrong one counts towards the lockout. */
final readonly class PasswordConfirmation
{
    public function __construct(
        private Transaccion $transaction,
        private BloqueoCuenta $lockout,
        private UsuarioRepositorio $users,
        private GobiernoRepositorio $audit,
    ) {
    }

    /** @param string $origin what was being changed, for the audit if the account gets locked */
    public function demand(Usuario $user, string $password, string $origin, ?string $ip, ?string $agent): void
    {
        if (null !== $user->passwordHash && Contrasenas::verificar($password, $user->passwordHash)) {
            return;
        }
        $this->transaction->ejecutar(function () use ($user, $origin, $ip, $agent): void {
            if ($this->lockout->registrarFallo($user, Reloj::ahora(), $ip)) {
                $this->audit->registrarAuditoria('ACCOUNT_LOCKED', 'INV_USUARIO', [
                    'username' => $user->username, 'origen' => $origin, 'intentos' => $user->intentosFallidos,
                    ...$this->lockout->detalle($user, $ip),
                ], $user->id, $ip, $agent);
            }
            $this->users->guardarEstadoAcceso($user);
        });
        throw ErrorDominio::invalido('INCORRECT_CURRENT_PASSWORD');
    }
}
