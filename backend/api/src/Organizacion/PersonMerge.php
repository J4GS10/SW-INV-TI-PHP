<?php

declare(strict_types=1);

namespace App\Organizacion;

use App\Catalogo\Infrastructure\CatalogoStore;
use App\Crud\Operaciones;
use App\Db\ClaveFlexible;
use App\Db\RowChangedByAnotherUser;
use App\Db\SchemaReferences;
use App\Db\Transaccion;
use App\Dominio\ErrorDominio;
use App\Dominio\Ident;
use App\Dominio\Origen;
use App\Dominio\Reloj;
use App\Dominio\Usuario;
use App\Inventario\SalidaDePersona;
use App\Organizacion\Infrastructure\CuentasStore;
use App\Organizacion\Infrastructure\PersonMergeStore;
use App\Seguridad\Alcance;

/**
 * Merges two records of the same person, with the rules of the other merges (App\Catalogo\RecordMerge): the target keeps
 * its data, its blanks are filled and, where both differ, whoever merges chooses. It cannot be undone.
 *
 * What is particular to people:
 * - the kardex is never rewritten: the absorbed person stays, inactive, and the target's file shows its history;
 * - a job in another country is not a different value but a previous job, with its employee code and its document.
 *   Only two different documents of the same country prove that they are not the same person;
 * - the corporate e-mail goes with the Active Directory account, or the next synchronization would bring the duplicate back;
 * - one account remains. The other is deactivated under the rules of a person leaving (App\Inventario\SalidaDePersona);
 * - password resets and single sign-on go to the e-mail, so each account keeps its own: whoever merges does not choose it.
 *   Only the directory may change it, and never that of an account they could not deactivate.
 *
 * @phpstan-type Field array{key: string, from: string, into: ?string}
 * @phpstan-type Clash array{kind: string, name: string, from: string, into: string}
 * @phpstan-type Side array{id: string, name: string, version: int}
 * @phpstan-type Account array{id: string, username: string, role: string, active: bool}
 * @phpstan-type Accounts array{swap: bool, kept: ?Account, discarded: ?Account}
 * @phpstan-type Summary array{from: Side, into: Side, conteos: object, total: int, fields: list<Field>, clashes: list<Clash>,
 *     account: ?array{kept: string, deactivated: ?string}}
 */
final readonly class PersonMerge
{
    /** Field => columns that travel together. The e-mail, the directory account and the previous job have rules of their own. */
    private const array FIELDS = [
        'person_name' => ['PER_Primer_Nombre', 'PER_Segundo_Nombre', 'PER_Primer_Apellido', 'PER_Segundo_Apellido'],
        'email' => ['PER_Email_Corporativo'],
        'directory' => ['PER_AD_GUID', 'PER_AD_DN', 'PER_AD_Sincronizado_En', 'PER_Email_Corporativo'],
        'phone' => ['PER_Telefono_Pais', 'PER_Telefono_Numero'],
        'employee_code' => ['PER_Employee_Code'],
        'national_id' => ['PER_National_Id_Country', 'PER_National_Id_Enc', 'PER_National_Id_Hash', 'PER_National_Id_Hint'],
        'department' => ['DEP_Departamento'],
        'position' => ['CAR_Cargo'],
        'manager' => ['PER_Jefe'],
        'site' => ['SED_Sede'],
        'previous_employment' => [],
    ];

    /** Names, where an accent or a capital letter is not a different value. */
    private const array FLEXIBLE = ['person_name', 'department', 'position', 'manager', 'site'];

    private const string TABLE = 'INV_PERSONA';

    public function __construct(
        private PersonMergeStore $store,
        private CatalogoStore $rows,
        private SchemaReferences $schema,
        private CuentasStore $accounts,
        private Identidades $identities,
        private Transaccion $transaction,
        private Alcance $scope,
        private Operaciones $crud,
    ) {
    }

    /** @return Summary fields: what the absorbed person adds (`into` null) or has different; clashes stop the merge */
    public function preview(string $from, string $into, Usuario $requester): array
    {
        $this->requireGlobalScope();
        [$source, $target] = $this->pair($from, $into);

        return $this->summary($source, $target, $requester);
    }

    /**
     * @param list<string> $take fields where the absorbed person's value wins
     *
     * @return array{id: string, conteos: object, total: int}
     */
    public function merge(string $from, string $into, array $take, int $fromVersion, int $intoVersion, Usuario $requester, Origen $origin): array
    {
        $this->requireGlobalScope();

        return $this->transaction->ejecutar(function () use ($from, $into, $take, $fromVersion, $intoVersion, $requester, $origin): array {
            $this->store->lock($from, $into);
            [$source, $target] = $this->pair($from, $into);
            foreach ([[$source, $fromVersion], [$target, $intoVersion]] as [$row, $expected]) {
                if ((int) $row['ROW_VERSION'] !== $expected) {
                    throw new RowChangedByAnotherUser(self::TABLE, $expected, (int) $row['ROW_VERSION']);
                }
            }
            $summary = $this->summary($source, $target, $requester);
            if ([] !== $summary['clashes']) {
                throw ErrorDominio::conflicto('PERSON_MERGE_CONFLICT');
            }
            if ([] !== array_diff($take, array_column($summary['fields'], 'key'))) {
                throw ErrorDominio::noProcesable('CATALOG_MERGE_FIELD_INVALID');
            }
            $blanks = array_column(array_filter($summary['fields'], static fn (array $f): bool => null === $f['into']), 'key');
            $taken = array_values(array_unique([...$blanks, ...$take]));

            $this->moveAccounts($from, $into, $this->accountsOf($from, $into));
            $this->transaction->sinViolaciones(function () use ($source, $target, $taken, $requester): void {
                $this->absorb($source, $target, $taken, $requester->id);
            }, ErrorDominio::conflicto('PERSON_MERGE_CONFLICT'));
            $this->crud->auditar('PERSON_MERGE', self::TABLE, [
                'origen' => Ident::aTexto($from), 'origen_nombre' => $summary['from']['name'], 'origen_email' => $source['PER_Email_Corporativo'],
                'origen_codigo' => $source['PER_Employee_Code'], 'origen_documento' => $source['PER_National_Id_Hint'],
                'destino' => Ident::aTexto($into), 'destino_nombre' => $summary['into']['name'], 'destino_email' => $target['PER_Email_Corporativo'],
                'conteos' => $summary['conteos'], 'datos' => $summary['fields'], 'datos_del_origen' => $taken, 'cuenta' => $summary['account'],
            ], $origin, null === $target['SED_Sede'] ? null : (int) $target['SED_Sede']);

            return ['id' => Ident::aTexto($into), 'conteos' => $summary['conteos'], 'total' => $summary['total']];
        });
    }

    /** @param Accounts $accounts */
    private function moveAccounts(string $from, string $into, array $accounts): void
    {
        $discarded = $accounts['discarded'];
        if ($accounts['swap'] || (null !== $discarded && $discarded['active'])) {
            // The identity columns are protected: they change without a user in the context.
            $this->scope->elevado(function () use ($from, $into, $accounts, $discarded): void {
                if (null !== $discarded && $discarded['active']) {
                    $this->accounts->actualizar($discarded['id'], ['USU_Estado' => 0]);
                }
                if ($accounts['swap']) {
                    $this->store->swapAccounts($from, $into);
                }
            });
        }
        if (null !== $discarded && $discarded['active']) {
            $this->identities->revocarAcceso($discarded['id']);
        }
    }

    /**
     * @param array<string, mixed> $source
     * @param array<string, mixed> $target
     * @param list<string>         $taken
     */
    private function absorb(array $source, array $target, array $taken, string $user): void
    {
        [$from, $into] = [(string) $source['PER_Persona'], (string) $target['PER_Persona']];
        foreach ($this->references() as $reference) {
            $this->rows->reapuntar($reference['table'], $reference['column'], $from, $into);
        }
        $this->store->moveReferencesBetweenPeople($from, $into);
        if (\in_array('previous_employment', $taken, true)) {
            $this->store->addPreviousEmployment($from, $into, !self::sameCountry($source, $target), !\in_array('national_id', $taken, true), $user);
        }

        $values = $from === $target['PER_Jefe'] ? ['PER_Jefe' => null] : [];
        foreach ($taken as $field) {
            foreach (self::FIELDS[$field] as $column) {
                $values[$column] = $source[$column];
            }
        }
        $now = Reloj::ahora();
        $this->store->absorb($from, $into, $values['SED_Sede'] ?? $target['SED_Sede'], $now);
        // What is unique and changes hands goes through a free value: the absorbed person keeps the one that is not used,
        // which is how a later synchronization recognizes it.
        $swapped = array_intersect_key($values, ['PER_Email_Corporativo' => true, 'PER_AD_GUID' => true]);
        $this->store->update($from, array_intersect_key(['PER_Email_Corporativo' => "unida.{$from}@duplicado.invalid", 'PER_AD_GUID' => null], $swapped));
        $this->store->update($into, [...$values, 'UPDATED_AT' => Reloj::aBd($now)]);
        $this->store->update($from, array_intersect_key($target, $swapped));
    }

    /**
     * @param array<string, mixed> $source
     * @param array<string, mixed> $target
     *
     * @return Summary
     */
    private function summary(array $source, array $target, Usuario $requester): array
    {
        [$from, $into] = [(string) $source['PER_Persona'], (string) $target['PER_Persona']];
        $counts = [];
        foreach ($this->references() as $reference) {
            $counts["{$reference['table']}.{$reference['column']}"] = $this->rows->cuantos($reference['table'], $reference['column'], $from);
        }
        $counts['INV_PERSONA.PER_Jefe'] = $this->store->peopleManagedBy($from, $into);
        $counts = array_filter($counts);
        $side = static fn (array $row): array => ['id' => Ident::aTexto((string) $row['PER_Persona']), 'name' => self::name($row), 'version' => (int) $row['ROW_VERSION']];

        $sourceDocuments = $this->store->documents($from);
        $targetDocuments = $this->store->documents($into);
        $clashes = [];
        foreach ($sourceDocuments as $country => $document) {
            if (isset($targetDocuments[$country]) && $targetDocuments[$country]['hash'] !== $document['hash']) {
                $clashes[] = ['kind' => 'national_id', 'name' => (string) $country, 'from' => $document['hint'], 'into' => $targetDocuments[$country]['hint']];
            }
        }
        foreach ($this->store->sharedLicences($from, $into) as $software) {
            $clashes[] = ['kind' => 'licence', 'name' => $software, 'from' => $side($source)['name'], 'into' => $side($target)['name']];
        }
        $accounts = $this->accountsOf($from, $into);
        $fields = $this->fields($source, $target, $targetDocuments, $accounts);
        if (null !== $accounts['kept'] && !$accounts['swap'] && !self::manageable($accounts['kept'], $requester)) {
            // Its e-mail does not change: it keeps its directory account, and if it has none it does not take the other's.
            $directory = array_column($fields, 'into', 'key');
            if (\array_key_exists('directory', $directory) && null === $directory['directory']) {
                $clashes[] = ['kind' => 'account_protected', 'name' => $accounts['kept']['username'], 'from' => $side($source)['name'], 'into' => $side($target)['name']];
            }
            $fields = array_values(array_filter($fields, static fn (array $f): bool => 'directory' !== $f['key']));
        }
        $touched = $accounts['swap'] ? [$accounts['kept'], $accounts['discarded']] : [$accounts['discarded']];
        foreach (array_filter($touched) as $account) {
            $own = $account['id'] === $requester->id;
            $clash = match (true) {
                // Whoever merges may move their own account to the record that remains, never close it.
                $own => $account === $accounts['discarded'] && $account['active'] ? 'account_own' : null,
                !SalidaDePersona::puedeDesactivarEnSalida($requester->rol, $account['role']) => 'account_protected',
                default => null,
            };
            if (null !== $clash) {
                $clashes[] = ['kind' => $clash, 'name' => $account['username'], 'from' => $side($source)['name'], 'into' => $side($target)['name']];
            }
        }
        $kept = $accounts['kept'];

        return [
            'from' => $side($source), 'into' => $side($target), 'conteos' => (object) $counts, 'total' => array_sum($counts),
            'fields' => $fields, 'clashes' => $clashes,
            'account' => null === $kept || ([] === array_filter($touched)) ? null
                : ['kept' => $kept['username'], 'deactivated' => true === ($accounts['discarded']['active'] ?? false) ? $accounts['discarded']['username'] : null],
        ];
    }

    /**
     * @param array<string, mixed>                             $source
     * @param array<string, mixed>                             $target
     * @param array<string, array{hash: string, hint: string}> $targetDocuments
     * @param Accounts                                         $accounts
     *
     * @return list<Field>
     */
    private function fields(array $source, array $target, array $targetDocuments, array $accounts): array
    {
        // Nobody is their own manager: a person managed by their duplicate has none.
        if ($target['PER_Persona'] === $source['PER_Jefe']) {
            $source['PER_Jefe'] = $source['MANAGER'] = null;
        }
        if ($source['PER_Persona'] === $target['PER_Jefe']) {
            $target['PER_Jefe'] = $target['MANAGER'] = null;
        }
        $sameCountry = self::sameCountry($source, $target);
        $linked = null !== $source['PER_AD_GUID'] || null !== $target['PER_AD_GUID'];
        $newDocument = null !== $source['PER_National_Id_Hash'] && !isset($targetDocuments[(string) $source['PER_National_Id_Country']]);
        $takesDocument = $newDocument && $sameCountry && null === $target['PER_National_Id_Hash'];

        $candidates = [
            'person_name' => [self::name($source), self::name($target)],
            'email' => match (true) {
                $linked => [null, null],
                // With an account there is nothing to choose: if it comes from the absorbed person, its e-mail comes with it.
                null !== $accounts['kept'] => [$accounts['swap'] ? $source['PER_Email_Corporativo'] : null, null],
                default => [$source['PER_Email_Corporativo'], $target['PER_Email_Corporativo']],
            },
            'directory' => [self::directoryAccount($source), self::directoryAccount($target)],
            'phone' => [$source['PER_Telefono_E164'] ?? null, $target['PER_Telefono_E164'] ?? null],
            'employee_code' => $sameCountry ? [$source['PER_Employee_Code'], $target['PER_Employee_Code']] : [null, null],
            'national_id' => $takesDocument ? [$source['PER_National_Id_Country'].' '.$source['PER_National_Id_Hint'], null] : [null, null],
            'department' => [$source['DEP_Nombre'], $target['DEP_Nombre']],
            'position' => [$source['CAR_Nombre'], $target['CAR_Nombre']],
            'manager' => [$source['MANAGER'], $target['MANAGER']],
            'site' => $sameCountry ? [$source['SED_Nombre'], $target['SED_Nombre']] : [null, null],
            // A job in another country, or a document of another country that would be lost.
            'previous_employment' => !$sameCountry || ($newDocument && !$takesDocument) ? [implode(' · ', array_filter([$source['PAI_Nombre'],
                $sameCountry ? null : $source['PER_Employee_Code'], $newDocument ? $source['PER_National_Id_Hint'] : null])), null] : [null, null],
        ];
        $fields = [];
        foreach ($candidates as $key => [$one, $other]) {
            $one = trim((string) $one);
            $other = trim((string) $other);
            $same = \in_array($key, self::FLEXIBLE, true) ? ClaveFlexible::texto($one) === ClaveFlexible::texto($other) : mb_strtolower($one) === mb_strtolower($other);
            if ('' !== $one && !$same) {
                $fields[] = ['key' => $key, 'from' => $one, 'into' => '' === $other ? null : $other];
            }
        }

        return $fields;
    }

    /** @param Account $account */
    private static function manageable(array $account, Usuario $requester): bool
    {
        return $account['id'] === $requester->id || SalidaDePersona::puedeDesactivarEnSalida($requester->rol, $account['role']);
    }

    /** @return Accounts the target's account stays, unless only the absorbed person's one exists or is active */
    private function accountsOf(string $from, string $into): array
    {
        $source = $this->store->account($from);
        $target = $this->store->account($into);
        $swap = null !== $source && (null === $target || ($source['active'] && !$target['active']));

        return ['swap' => $swap, 'kept' => $swap ? $source : $target, 'discarded' => $swap ? $target : $source];
    }

    /** @return list<array{table: string, column: string, rule: string}> everything that points to a person, except their account and other people */
    private function references(): array
    {
        return array_values(array_filter($this->schema->childrenOf(self::TABLE, 'PER_Persona'), static fn (array $r): bool => 'INV_USUARIO' !== $r['table']));
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} */
    private function pair(string $from, string $into): array
    {
        if ($from === $into) {
            throw ErrorDominio::noProcesable('CATALOG_MERGE_SAME_ITEM');
        }
        $source = $this->store->person($from) ?? throw ErrorDominio::noEncontrado('PERSON_NOT_FOUND');
        $target = $this->store->person($into) ?? throw ErrorDominio::noEncontrado('PERSON_NOT_FOUND');
        if (1 !== (int) $target['PER_Estado']) {
            throw ErrorDominio::conflicto('CATALOG_MERGE_TARGET_INACTIVE');
        }

        return [$source, $target];
    }

    /**
     * Without a site there is no country to compare: it is taken as the same one.
     *
     * @param array<string, mixed> $source
     * @param array<string, mixed> $target
     */
    private static function sameCountry(array $source, array $target): bool
    {
        return null === $source['PER_PAI_Country'] || null === $target['PER_PAI_Country'] || (int) $source['PER_PAI_Country'] === (int) $target['PER_PAI_Country'];
    }

    /** @param array<string, mixed> $person */
    private static function directoryAccount(array $person): ?string
    {
        return null === $person['PER_AD_GUID'] ? null : (string) $person['PER_Email_Corporativo'];
    }

    /** @param array<string, mixed> $person */
    private static function name(array $person): string
    {
        return implode(' ', array_filter(array_map(static fn (string $column): string => trim((string) $person[$column]), self::FIELDS['person_name'])));
    }

    /** Merging moves records of every site. */
    private function requireGlobalScope(): void
    {
        if ($this->scope->actual()?->restringido()) {
            throw ErrorDominio::prohibido('CATALOG_MERGE_REQUIRES_GLOBAL_SCOPE');
        }
    }
}
