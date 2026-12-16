<?php

declare(strict_types=1);

namespace App\Organizacion;

use App\Db\Transaccion;
use App\Dominio\ErrorDominio;
use App\Dominio\Roles;
use App\Organizacion\Infrastructure\CuentasStore;
use App\Repositorio\GobiernoRepositorio;

/**
 * Takes the test accounts out of service before real use: they share one password and one of them is a SUPER_ADMIN.
 * They are deactivated, not deleted (their history stays), their sessions are closed and it is audited. It refuses
 * when nobody else could administer the system afterwards.
 */
final readonly class TestAccountsRetirement
{
    /** `app:test-accounts` gives each account the address <username>@<this>; that pair is what identifies them. */
    public const string EMAIL_DOMAIN = 'pruebas.local';

    public function __construct(
        private CuentasStore $accounts,
        private Identidades $identities,
        private GobiernoRepositorio $audit,
        private Transaccion $transaction,
    ) {
    }

    /** @return array{retired: list<string>, it_administrators: int} who was deactivated and how many IT administrators remain */
    public function retire(string $operator): array
    {
        $operator = trim($operator);
        if ('' === $operator) {
            throw ErrorDominio::invalido('OPERATOR_REQUIRED');
        }

        return $this->transaction->ejecutar(function () use ($operator): array {
            $accounts = $this->accounts->activeTestAccounts();
            $ids = array_column($accounts, 'id');
            if ([] !== $accounts && 0 === $this->accounts->activeWithOwnPassword(Roles::SUPER_ADMIN, $ids)) {
                throw ErrorDominio::conflicto('NO_OTHER_SUPER_ADMIN');
            }
            foreach ($accounts as $account) {
                $this->accounts->actualizar($account['id'], ['USU_Estado' => 0]);
                $this->identities->revocarAcceso($account['id']);
            }
            $names = array_column($accounts, 'username');
            if ([] !== $names) {
                $this->audit->registrarAuditoria('TEST_ACCOUNTS_RETIRED', 'INV_USUARIO', ['cuentas' => $names, 'operador' => mb_substr($operator, 0, 120),
                    'usuario_servidor' => mb_substr((string) getenv('OPERADOR_SO'), 0, 120) ?: null], null, null, 'console');
            }

            return ['retired' => $names, 'it_administrators' => $this->accounts->activeWithOwnPassword(Roles::ADMIN_TI, $ids)];
        });
    }
}
