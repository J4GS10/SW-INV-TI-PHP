<?php

declare(strict_types=1);

namespace App\Organizacion;

use App\Correo\Notificador;
use App\Db\Transaccion;
use App\Dominio\ErrorDominio;
use App\Dominio\Persona;
use App\Dominio\Reloj;
use App\Dominio\Usuario;
use App\Autenticacion\IntentosFallidos;
use App\Organizacion\Infrastructure\AccountMailboxStore;
use App\Repositorio\CredencialesRepositorio;
use App\Repositorio\GobiernoRepositorio;
use App\Repositorio\UsuarioRepositorio;
use App\Seguridad\Alcance;
use App\Seguridad\Contrasenas;

/**
 * Where each account receives its messages. The employee's e-mail is an identity and stays unique; the account's may
 * repeat, so that the administration account and the personal one of the same person share a mailbox.
 *
 * An administration account may have no employee behind it (the root account never has). Its record holds an internal
 * address, or the real one until the employee who owns it is registered: then the account hands it over.
 */
final readonly class AccountMailbox
{
    public function __construct(
        private AccountMailboxStore $store,
        private UsuarioRepositorio $accounts,
        private CredencialesRepositorio $credentials,
        private GobiernoRepositorio $audit,
        private Notificador $notifier,
        private IntentosFallidos $failures,
        private Transaccion $transaction,
        private Alcance $scope,
    ) {
    }

    public static function internalAddress(string $person): string
    {
        return 'cuenta.'.strtolower($person).'@'.Persona::INTERNAL_DOMAIN;
    }

    /**
     * Frees an employee e-mail held only by accounts without an employee. Call it inside the transaction that will use it.
     *
     * @return array<string, string> person => internal address it now holds
     */
    public function handOver(string ...$emails): array
    {
        $wanted = array_fill_keys(array_map(static fn (string $e): string => mb_strtolower(trim($e)), $emails), true);

        return $this->scope->elevado(function () use ($wanted): array {
            $freed = [];
            foreach ($this->store->handable() as $row) {
                if (!isset($wanted[$row['email']])) {
                    continue;
                }
                $freed[$row['person']] = self::internalAddress($row['person']);
                $this->store->setPersonEmail($row['person'], $freed[$row['person']]);
                $this->audit->registrarAuditoria('ACCOUNT_EMAIL_HANDED_OVER', 'INV_USUARIO', ['username' => $row['username'], 'email' => $row['email']]);
            }

            return $freed;
        });
    }

    /** The administrator of the system moves the messages of their own account, proving again who they are. */
    public function changeOwn(Usuario $account, string $email, string $password, ?string $ip, ?string $userAgent): void
    {
        if (!Contrasenas::verificar($password, $account->passwordHash)) {
            $this->failures->registrar($account, Reloj::ahora(), null, 'notification_email', $ip, $userAgent);
            throw ErrorDominio::invalido('INCORRECT_CURRENT_PASSWORD');
        }
        $person = $this->accounts->persona($account);
        $before = $person?->correo;
        $email = mb_strtolower(trim($email));
        if ($email === mb_strtolower((string) $before)) {
            return;
        }
        $this->transaction->ejecutar(function () use ($account, $email, $before, $ip, $userAgent): void {
            $this->scope->elevado(fn () => $this->store->setNotificationEmail($account->id, $email));
            // A link asked for earlier went to the previous address.
            $this->credentials->invalidarResets($account->id);
            $this->credentials->invalidarOtps($account->id);
            $this->audit->registrarAuditoria('NOTIFICATION_EMAIL_CHANGED', 'INV_USUARIO', ['username' => $account->username, 'antes' => $before, 'despues' => $email], $account->id, $ip, $userAgent);
        });
        // To the previous address: if it was not its owner, that is where they will find out.
        $this->notifier->eventoSeguridad('correo_de_avisos', $person?->nombreCorto() ?? $account->username, $account->username, $before, ['nuevo' => $email, 'ip' => $ip ?? '']);
    }
}
