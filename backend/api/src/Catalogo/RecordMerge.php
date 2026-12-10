<?php

declare(strict_types=1);

namespace App\Catalogo;

use App\Catalogo\Infrastructure\CatalogoStore;
use App\Catalogo\Infrastructure\MergeStore;
use App\Crud\Operaciones;
use App\Db\ClaveFlexible;
use App\Db\LogicalDelete;
use App\Db\RecordInUse;
use App\Db\RowChangedByAnotherUser;
use App\Db\SchemaReferences;
use App\Db\Transaccion;
use App\Dominio\ErrorDominio;
use App\Dominio\Origen;
use App\Dominio\Reloj;
use App\Seguridad\Alcance;

/**
 * Merges two suppliers or two models that are the same one, with the mechanism of the generic catalogs
 * (App\Catalogo\CatalogoGenerico): every row that points to the absorbed record moves to the target. The absorbed
 * one is archived, pointing to the target, and it cannot be undone.
 *
 * The target keeps its data, its blanks are filled from the absorbed record and, where both differ, whoever merges
 * chooses. preview() shows all of it; merge() needs the versions that were shown, so nobody confirms something else.
 *
 * @phpstan-type Field array{key: string, from: string, into: ?string}
 * @phpstan-type Pair array{name: string, from: string, into: string}
 * @phpstan-type Clash array{kind: string, name: string, from: string, into: string}
 * @phpstan-type Side array{id: int, name: string, version: int}
 * @phpstan-type Summary array{from: Side, into: Side, conteos: object, total: int, fields: list<Field>, discarded: list<Pair>, clashes: list<Clash>}
 */
final readonly class RecordMerge
{
    public const string SUPPLIER = 'supplier';
    public const string MODEL = 'model';

    private const array SUBJECTS = [
        self::SUPPLIER => ['table' => 'INV_PROVEEDOR', 'key' => 'PRV_Proveedor', 'prefix' => 'PRV', 'missing' => 'SUPPLIER_NOT_FOUND', 'fields' => [
            'tax_id' => ['PRV_Identificacion_Fiscal'], 'contact' => ['PRV_Contacto'], 'email' => ['PRV_Email'],
            'phone' => ['PRV_Telefono_Pais', 'PRV_Telefono_Numero'], 'address' => ['PRV_Direccion'],
        ]],
        self::MODEL => ['table' => 'INV_MODELO', 'key' => 'MOD_Modelo', 'prefix' => 'MOD', 'missing' => 'MODEL_NOT_FOUND', 'fields' => [
            'asset_type' => ['TAC_Tipo_Activo'], 'release_year' => ['MOD_Anio_Lanzamiento'],
            'connection_type' => ['TCN_Tipo_Conexion'], 'support_end' => ['MOD_Fin_Soporte'],
        ]],
    ];

    /** Fields that hold a reference: shown by its name. */
    private const array REFERENCES = [
        'asset_type' => ['INV_TIPO_ACTIVO', 'TAC_Tipo_Activo', 'TAC_Nombre'],
        'connection_type' => ['INV_TIPO_CONEXION', 'TCN_Tipo_Conexion', 'TCN_Nombre'],
    ];

    /** Fields where a dash, an accent or a capital letter is not a different value. */
    private const array FLEXIBLE = ['tax_id', 'contact', 'address'];

    public function __construct(
        private MergeStore $store,
        private CatalogoStore $catalogs,
        private SchemaReferences $schema,
        private LogicalDelete $logicalDelete,
        private Transaccion $transaction,
        private Alcance $scope,
        private Operaciones $crud,
    ) {
    }

    /** @return Summary fields: what the absorbed record adds (`into` null) or has different; clashes stop the merge */
    public function preview(string $subject, int $from, int $into): array
    {
        $this->requireGlobalScope();
        [$source, $target] = $this->pair($subject, $from, $into);

        return $this->summary($subject, $source, $target);
    }

    /**
     * @param list<string> $take fields where the absorbed record's value wins
     *
     * @return array{id: int, conteos: object, total: int}
     */
    public function merge(string $subject, int $from, int $into, array $take, int $fromVersion, int $intoVersion, Origen $origin): array
    {
        $this->requireGlobalScope();
        $d = self::definition($subject);

        return $this->transaction->ejecutar(function () use ($subject, $d, $from, $into, $take, $fromVersion, $intoVersion, $origin): array {
            $this->store->lock($d['table'], $d['key'], $from, $into);
            [$source, $target] = $this->pair($subject, $from, $into);
            foreach ([[$source, $fromVersion], [$target, $intoVersion]] as [$row, $expected]) {
                if ((int) $row['ROW_VERSION'] !== $expected) {
                    throw new RowChangedByAnotherUser($d['table'], $expected, (int) $row['ROW_VERSION']);
                }
            }
            $summary = $this->summary($subject, $source, $target);
            if ([] !== $summary['clashes']) {
                throw ErrorDominio::conflicto('CATALOG_MERGE_CONFLICT');
            }
            if ([] !== array_diff($take, array_column($summary['fields'], 'key'))) {
                throw ErrorDominio::noProcesable('CATALOG_MERGE_FIELD_INVALID');
            }
            $taken = array_values(array_unique([...self::blanks($summary['fields']), ...$take]));
            $this->absorb($subject, $source, $target, $taken);
            $this->crud->auditar('CATALOG_MERGE', $d['table'], [
                'origen' => $from, 'origen_nombre' => $summary['from']['name'], 'destino' => $into, 'destino_nombre' => $summary['into']['name'],
                'conteos' => $summary['conteos'], 'datos' => $summary['fields'], 'datos_del_origen' => $taken, 'repetidos' => $summary['discarded'],
            ], $origin);

            return ['id' => $into, 'conteos' => $summary['conteos'], 'total' => $summary['total']];
        });
    }

    /**
     * The twin models of two brands that are being merged: same name, so the first becomes the second. It runs
     * inside the caller's transaction; the target keeps its data, with its blanks filled.
     */
    public function absorbTwinModel(int $from, int $into): void
    {
        $this->store->lock('INV_MODELO', 'MOD_Modelo', $from, $into);
        $source = $this->required(self::MODEL, $from);
        $target = $this->required(self::MODEL, $into);
        $this->absorb(self::MODEL, $source, $target, self::blanks($this->fields(self::MODEL, $source, $target)));
    }

    /** Two models with a different asset type are different things; one without type (legacy) takes the other's. */
    public function sameAssetType(int $one, int $other): bool
    {
        return self::compatibleTypes($this->required(self::MODEL, $one), $this->required(self::MODEL, $other));
    }

    /**
     * @param array<string, mixed> $source
     * @param array<string, mixed> $target
     * @param list<string>         $take
     */
    private function absorb(string $subject, array $source, array $target, array $take): void
    {
        $d = self::definition($subject);
        [$from, $into] = [(int) $source[$d['key']], (int) $target[$d['key']]];
        $conflict = ErrorDominio::conflicto('CATALOG_MERGE_CONFLICT');
        $this->transaction->sinViolaciones(function () use ($subject, $d, $from, $into): void {
            if (self::MODEL === $subject) {
                $this->store->dropSharedModelRows($from, $into);
            }
            foreach ($this->schema->childrenOf($d['table'], $d['key']) as $reference) {
                $this->catalogs->reapuntar($reference['table'], $reference['column'], $from, $into);
            }
        }, $conflict);
        $now = Reloj::aBd(Reloj::ahora());
        $this->catalogs->actualizar($d['table'], $d['key'], $from, ["{$d['prefix']}_Merged_Into" => $into, "{$d['prefix']}_Merged_At" => $now]);
        try {
            $this->logicalDelete->archive($d['table'], $d['key'], $from);
        } catch (RecordInUse) {
            throw $conflict;
        }
        // Once archived it no longer holds its tax id, so the target can take it.
        $values = [];
        foreach ($take as $field) {
            foreach ($d['fields'][$field] ?? [] as $column) {
                $values[$column] = $source[$column];
            }
        }
        if ([] !== $values) {
            $this->catalogs->actualizar($d['table'], $d['key'], $into, self::SUPPLIER === $subject ? [...$values, 'UPDATED_AT' => $now] : $values);
        }
    }

    /**
     * @param array<string, mixed> $source
     * @param array<string, mixed> $target
     *
     * @return Summary
     */
    private function summary(string $subject, array $source, array $target): array
    {
        $d = self::definition($subject);
        [$from, $into] = [(int) $source[$d['key']], (int) $target[$d['key']]];
        $counts = [];
        foreach ($this->schema->childrenOf($d['table'], $d['key']) as $reference) {
            $n = $this->catalogs->cuantos($reference['table'], $reference['column'], $from);
            if (self::MODEL === $subject) {
                $n -= $this->store->sharedModelRows($reference['table'], $from, $into);
            }
            if ($n > 0) {
                $counts["{$reference['table']}.{$reference['column']}"] = $n;
            }
        }
        $side = static fn (array $row, int $id): array => ['id' => $id, 'name' => (string) $row["{$d['prefix']}_Nombre"], 'version' => (int) $row['ROW_VERSION']];
        $discarded = $clashes = [];
        if (self::MODEL === $subject) {
            $discarded = array_values(array_filter($this->store->sharedDefaults($from, $into), static fn (array $v): bool => $v['from'] !== $v['into']));
        } else {
            $clashes = array_map(static fn (array $r): array => ['kind' => 'document', ...$r], $this->store->repeatedReceipts($from, $into));
        }

        return [
            'from' => $side($source, $from), 'into' => $side($target, $into),
            'conteos' => (object) $counts, 'total' => array_sum($counts),
            'fields' => $this->fields($subject, $source, $target), 'discarded' => $discarded, 'clashes' => $clashes,
        ];
    }

    /**
     * @param array<string, mixed> $source
     * @param array<string, mixed> $target
     *
     * @return list<Field>
     */
    private function fields(string $subject, array $source, array $target): array
    {
        $fields = [];
        foreach (self::definition($subject)['fields'] as $key => $columns) {
            $from = $this->text($key, $columns, $source);
            $into = $this->text($key, $columns, $target);
            $same = null !== $from && null !== $into
                && (\in_array($key, self::FLEXIBLE, true) ? ClaveFlexible::texto($from) === ClaveFlexible::texto($into) : mb_strtolower($from) === mb_strtolower($into));
            if (null !== $from && !$same) {
                $fields[] = ['key' => $key, 'from' => $from, 'into' => $into];
            }
        }

        return $fields;
    }

    /**
     * @param list<Field> $fields
     *
     * @return list<string> the fields the target does not have
     */
    private static function blanks(array $fields): array
    {
        return array_column(array_filter($fields, static fn (array $f): bool => null === $f['into']), 'key');
    }

    /**
     * @param list<string>         $columns
     * @param array<string, mixed> $row
     */
    private function text(string $key, array $columns, array $row): ?string
    {
        // The last column decides: a country code alone is not a phone.
        $value = trim((string) ($row[$columns[\count($columns) - 1]] ?? ''));
        if ('' === $value) {
            return null;
        }
        if (isset(self::REFERENCES[$key])) {
            return $this->store->name(...[...self::REFERENCES[$key], (int) $value]) ?? $value;
        }

        return match ($key) {
            'phone' => trim('+'.ltrim((string) $row[$columns[0]], '+').' '.$value, '+ '),
            'support_end' => substr($value, 0, 10),
            default => $value,
        };
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} */
    private function pair(string $subject, int $from, int $into): array
    {
        if ($from === $into) {
            throw ErrorDominio::noProcesable('CATALOG_MERGE_SAME_ITEM');
        }
        $source = $this->required($subject, $from);
        $target = $this->required($subject, $into);
        if (self::SUPPLIER === $subject && 1 !== (int) $target['PRV_Activo']) {
            throw ErrorDominio::conflicto('CATALOG_MERGE_TARGET_INACTIVE');
        }
        if (self::MODEL === $subject && (int) $source['MAR_Marca'] !== (int) $target['MAR_Marca']) {
            throw ErrorDominio::noProcesable('MODEL_MERGE_OTHER_BRAND');
        }
        if (self::MODEL === $subject && !self::compatibleTypes($source, $target)) {
            throw ErrorDominio::noProcesable('MODEL_MERGE_OTHER_TYPE');
        }

        return [$source, $target];
    }

    /**
     * @param array<string, mixed> $one
     * @param array<string, mixed> $other
     */
    private static function compatibleTypes(array $one, array $other): bool
    {
        return null === $one['TAC_Tipo_Activo'] || null === $other['TAC_Tipo_Activo'] || (int) $one['TAC_Tipo_Activo'] === (int) $other['TAC_Tipo_Activo'];
    }

    /** @return array<string, mixed> */
    private function required(string $subject, int $id): array
    {
        $d = self::definition($subject);

        return $this->store->row($d['table'], $d['key'], $id) ?? throw ErrorDominio::noEncontrado($d['missing']);
    }

    /** @return array{table: string, key: string, prefix: string, missing: string, fields: array<string, list<string>>} */
    private static function definition(string $subject): array
    {
        return self::SUBJECTS[$subject] ?? throw new \LogicException("Unknown merge: {$subject}");
    }

    /** Suppliers and models are shared: merging moves records of every site. */
    private function requireGlobalScope(): void
    {
        if ($this->scope->actual()?->restringido()) {
            throw ErrorDominio::prohibido('CATALOG_MERGE_REQUIRES_GLOBAL_SCOPE');
        }
    }
}
