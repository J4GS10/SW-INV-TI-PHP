<?php

declare(strict_types=1);

namespace App\Organizacion;

use App\Crud\Operaciones;
use App\Db\Transaccion;
use App\Dominio\ErrorDominio;
use App\Dominio\Origen;
use App\Dominio\Roles;
use App\Dominio\Usuario;
use App\Organizacion\Infrastructure\SetupStore;
use App\Seguridad\Alcance;
use App\Seguridad\PoliticaContrasenas;

/**
 * First steps of a new installation, each role with its own part: the system administrator appoints the person in charge
 * of IT (only name, e-mail and username) and that person builds the company: sites, departments, positions and catalogs.
 * The department and position every person needs are created with the appointment; IT renames them if it wants to.
 */
final readonly class InitialSetup
{
    /** Department and position of the IT lead, in the language the installation is being set up in. */
    private const array LEAD = [
        'es' => ['Tecnología de la Información', 'Administrador de TI'],
        'en' => ['Information Technology', 'IT Administrator'],
        'it' => ['Tecnologie dell’informazione', 'Amministratore IT'],
    ];

    /** Department and position of the accounts that belong to no employee, created by the installation (App\Esquema\CuentaInicial). */
    public const string SYSTEM_UNIT = 'SysAdmin';

    public function __construct(
        private SetupStore $store,
        private Operaciones $crud,
        private Departamentos $departments,
        private Personas $people,
        private Identidades $accounts,
        private PoliticaContrasenas $passwords,
        private Transaccion $transaction,
        private Alcance $scope,
    ) {
    }

    public function needsItLead(): bool
    {
        return !$this->store->everHadItAdministrator();
    }

    /**
     * Person, account, department and position, all or nothing. Only once: later accounts are created in the usual way.
     *
     * @param array{first_name: string, last_name: string, email: string, username: string, language: string} $lead
     *
     * @return string the temporary password, shown once
     */
    public function appointItLead(array $lead, Usuario $requester, Origen $origin, callable $audit): string
    {
        $password = $this->passwords->generarTemporal($lead['username']);
        $this->transaction->ejecutar(function () use ($lead, $requester, $origin, $audit, $password): void {
            $this->store->lock();
            if (!$this->needsItLead()) {
                throw ErrorDominio::conflicto('IT_LEAD_ALREADY_EXISTS');
            }
            [$department, $position] = self::LEAD[$lead['language']] ?? self::LEAD['es'];
            $departmentId = $this->store->departmentId($department)
                ?? (int) $this->departments->crear(['DEP_Nombre' => $department, 'DEP_Codigo_Costos' => null, 'DEP_Descripcion' => null], $origin)['DEP_Departamento'];
            $positionId = $this->store->positionId($position)
                ?? (int) $this->crud->crear(Entidades::cargo(), ['CAR_Nombre' => $position, 'CAR_Es_Jefatura' => true, 'CAR_Descripcion' => null], $origin, ['nombre' => $position])['CAR_Cargo'];
            $person = $this->people->crear([
                'PER_Primer_Nombre' => $lead['first_name'], 'PER_Segundo_Nombre' => null, 'PER_Primer_Apellido' => $lead['last_name'], 'PER_Segundo_Apellido' => null,
                'PER_Email_Corporativo' => $lead['email'], 'PER_Telefono_Pais' => null, 'PER_Telefono_Numero' => null, 'PER_Employee_Code' => null,
                'DEP_Departamento' => $departmentId, 'CAR_Cargo' => $positionId, 'PER_Jefe' => null, 'SED_Sede' => null, 'PER_Modalidad' => WorkMode::Office->value,
            ], $origin);
            $this->accounts->crear(['USU_Username' => $lead['username'], 'USU_Password' => $password, 'USU_Rol' => Roles::ADMIN_TI, 'USU_SSO_Habilitado' => false,
                'USU_SSO_Provider' => null, 'PER_Persona' => (string) $person['PER_Persona'], 'USU_Alcance_Global' => true, 'sedes' => []], $requester, $audit);
        });

        return $password;
    }

    /** @return array{sites: bool, areas: bool, departments: bool, models: bool, people: bool, assets: bool}|null what IT already has; null for whoever only manages some sites */
    public function progress(): ?array
    {
        return null !== $this->scope->sedesVisibles() ? null : $this->store->progress([self::SYSTEM_UNIT, ...array_column(self::LEAD, 0)]);
    }
}
