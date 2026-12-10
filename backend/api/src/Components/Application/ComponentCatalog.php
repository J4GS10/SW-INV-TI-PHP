<?php

declare(strict_types=1);

namespace App\Components\Application;

use App\Components\Domain\ComponentKey;
use App\Components\Infrastructure\ComponentRepository;
use App\Db\Transaccion;
use App\Dominio\ErrorDominio;
use App\Repositorio\GobiernoRepositorio;
use App\Seguridad\Alcance;

/**
 * The master catalog of components (processors, operating systems, graphics cards and any specification
 * kept as a catalog): each one is entered once, by maker, family, generation and exact model, and every
 * asset points to it. Two spellings of the same component are refused (App\Components\Domain\ComponentKey),
 * so reports such as «how many people have an Intel Core i7 of 11th generation» count clean data.
 * A component is never deleted: it is deactivated, or merged into the right one with its assets.
 */
final readonly class ComponentCatalog
{
    public const array LEVELS = ['manufacturer', 'family', 'generation', 'model'];

    public function __construct(
        private ComponentRepository $components,
        private Transaccion $transaction,
        private GobiernoRepositorio $audit,
        private Alcance $scope,
    ) {
    }

    /** @return list<array{id: int, name: string, active: int}> */
    public function types(): array
    {
        return array_map(static fn (array $r): array => ['id' => (int) $r['ID'], 'name' => (string) $r['NAME'], 'active' => (int) $r['ACTIVE']],
            $this->components->catalogTypes());
    }

    /** @return list<array<string, mixed>> */
    public function list(?int $specification, bool $inactive): array
    {
        return array_map(self::toApi(...), $this->components->all($specification, $inactive));
    }

    /**
     * @param array{specification_type: int, manufacturer: string, family: string, generation: ?string, model: ?string} $input
     *
     * @return array<string, mixed>
     */
    public function create(array $input, string $user, ?string $ip): array
    {
        $specification = $input['specification_type'];
        if (!$this->components->isCatalogType($specification)) {
            throw ErrorDominio::noProcesable('SPECIFICATION_NOT_A_CATALOG');
        }
        $columns = $this->columns($specification, $input);

        return $this->transaction->ejecutarUnica(function () use ($specification, $columns, $user, $ip): array {
            $this->requireFreeKey($specification, (string) $columns['CMP_KEY'], null);
            $id = $this->components->insert(['CMP_TES_SPECIFICATION_TYPE' => $specification, ...$columns], $user);
            $this->audit->registrarAuditoria('CREATE', 'CAT_COMPONENT', ['id' => $id, ...$columns], $user, $ip);

            return $this->get($id);
        }, ErrorDominio::conflicto('COMPONENT_ALREADY_EXISTS'));
    }

    /**
     * Corrects a component. If its name changes, the assets and models that use it take the new name.
     *
     * @param array{manufacturer: string, family: string, generation: ?string, model: ?string} $input
     *
     * @return array<string, mixed>
     */
    public function update(int $id, array $input, string $user, ?string $ip): array
    {
        return $this->transaction->ejecutarUnica(function () use ($id, $input, $user, $ip): array {
            $current = $this->locked($id);
            $specification = (int) $current['CMP_TES_SPECIFICATION_TYPE'];
            $columns = $this->columns($specification, $input);
            $this->requireFreeKey($specification, (string) $columns['CMP_KEY'], $id);
            $renamed = $columns['CMP_NAME'] !== $current['CMP_NAME'];
            if ($renamed && ((int) $current['ASSETS'] > 0 || (int) $current['MODELS'] > 0)) {
                $this->requireGlobalScope();
            }
            $this->components->update($id, $columns, $user);
            $moved = $renamed ? $this->components->repoint($id, (string) $columns['CMP_NAME']) : ['assets' => 0, 'models' => 0];
            $this->audit->registrarAuditoria('UPDATE', 'CAT_COMPONENT', ['id' => $id, 'antes' => $current['CMP_NAME'], 'cambios' => $columns, ...$moved], $user, $ip);

            return $this->get($id);
        }, ErrorDominio::conflicto('COMPONENT_ALREADY_EXISTS'));
    }

    /**
     * An inactive component is no longer offered; the assets that have it keep it.
     *
     * @return array<string, mixed>
     */
    public function setActive(int $id, bool $active, string $user, ?string $ip): array
    {
        return $this->transaction->ejecutarUnica(function () use ($id, $active, $user, $ip): array {
            $current = $this->locked($id);
            if ($active && null !== $current['CMP_MERGED_INTO']) {
                throw ErrorDominio::conflicto('CATALOG_ITEM_MERGED');
            }
            if ($active) {
                $this->requireFreeKey((int) $current['CMP_TES_SPECIFICATION_TYPE'], (string) $current['CMP_KEY'], $id);
            }
            $this->components->update($id, ['CMP_ACTIVE' => $active ? 1 : 0], $user);
            $this->audit->registrarAuditoria('UPDATE', 'CAT_COMPONENT', ['id' => $id, 'activo' => $active], $user, $ip);

            return $this->get($id);
        }, ErrorDominio::conflicto('COMPONENT_ALREADY_EXISTS'));
    }

    /**
     * What merging would move, in every site: the assets and the models that use `$from`.
     *
     * @return array{conteos: object, total: int}
     */
    public function mergePreview(int $from, int $into): array
    {
        $this->requireGlobalScope();
        [$source] = $this->mergePair($from, $into);
        $counts = array_filter(['INV_ESPECIFICACION.ESP_CMP_Component' => (int) $source['ASSETS'], 'CAT_MODEL_SPECIFICATION.MSP_CMP_COMPONENT' => (int) $source['MODELS']]);

        return ['conteos' => (object) $counts, 'total' => array_sum($counts)];
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} both components, once it is clear they can be merged */
    private function mergePair(int $from, int $into): array
    {
        if ($from === $into) {
            throw ErrorDominio::noProcesable('CATALOG_MERGE_SAME_ITEM');
        }
        $source = $this->required($from);
        $target = $this->required($into);
        if ((int) $source['CMP_TES_SPECIFICATION_TYPE'] !== (int) $target['CMP_TES_SPECIFICATION_TYPE']) {
            throw ErrorDominio::noProcesable('COMPONENT_MERGE_OTHER_TYPE');
        }
        if (1 !== (int) $target['CMP_ACTIVE'] || null !== $source['CMP_MERGED_INTO']) {
            throw ErrorDominio::conflicto('CATALOG_ITEM_MERGED');
        }

        return [$source, $target];
    }

    /**
     * Two entries that are the same component become one: the assets and models of `$from` move to `$into`,
     * and `$from` stays inactive, pointing to it. It moves records of every site, so it needs a global scope.
     *
     * @return array{assets: int, models: int, component: array<string, mixed>}
     */
    public function merge(int $from, int $into, string $user, ?string $ip): array
    {
        $this->requireGlobalScope();
        if ($from === $into) {
            throw ErrorDominio::noProcesable('CATALOG_MERGE_SAME_ITEM');
        }

        return $this->transaction->ejecutar(function () use ($from, $into, $user, $ip): array {
            // Always in the same order, so two crossed merges wait for each other instead of deadlocking.
            foreach ([min($from, $into), max($from, $into)] as $id) {
                $this->components->lock($id) || throw ErrorDominio::noEncontrado('COMPONENT_NOT_FOUND');
            }
            [$source, $target] = $this->mergePair($from, $into);
            $moved = $this->components->repoint($from, (string) $target['CMP_NAME']);
            $this->components->markMerged($from, $into, $user);
            $this->audit->registrarAuditoria('CATALOG_MERGE', 'CAT_COMPONENT', ['origen' => $from, 'origen_nombre' => $source['CMP_NAME'],
                'destino' => $into, 'destino_nombre' => $target['CMP_NAME'], ...$moved], $user, $ip);

            return [...$moved, 'component' => $this->get($into)];
        });
    }

    /**
     * Assets and people per component of a type, at the level asked (maker, family, generation or exact model),
     * within the sites the user sees.
     *
     * @return list<array<string, mixed>>
     */
    public function usage(int $specification, string $level, ?int $site): array
    {
        if (!\in_array($level, self::LEVELS, true)) {
            throw ErrorDominio::noProcesable('INVALID_LEVEL');
        }
        $site = $this->scope->exigirSede($site, requerida: false);

        return array_map(static fn (array $r): array => [
            'component_id' => isset($r['CMP_COMPONENT']) ? (int) $r['CMP_COMPONENT'] : null,
            'manufacturer' => $r['CMP_MANUFACTURER'],
            'family' => $r['CMP_FAMILY'] ?? null,
            'generation' => $r['CMP_GENERATION'] ?? null,
            'model' => $r['CMP_MODEL'] ?? null,
            'name' => $r['CMP_NAME'] ?? null,
            'assets' => (int) $r['ASSETS'],
            'people' => (int) $r['PEOPLE'],
        ], $this->components->usage($specification, $level, $site, $this->scope->lectura('INV_ACTIVO', 'a')));
    }

    /** @return array<string, mixed> */
    public function get(int $id): array
    {
        return self::toApi($this->required($id));
    }

    /**
     * The stored columns of a component: each field cleaned, the maker and family written as they already are
     * in the catalog («intel» becomes «Intel» if Intel exists), its key and its name.
     *
     * @param array{manufacturer: string, family: string, generation?: ?string, model?: ?string} $input
     *
     * @return array<string, string|null>
     */
    private function columns(int $specification, array $input): array
    {
        $maker = ComponentKey::clean($input['manufacturer']);
        $family = ComponentKey::clean($input['family']);
        $generation = ComponentKey::clean((string) ($input['generation'] ?? ''));
        $model = ComponentKey::clean((string) ($input['model'] ?? ''));
        if ('' === ComponentKey::maker($maker) || '' === ComponentKey::family($family, $maker)) {
            throw ErrorDominio::noProcesable('COMPONENT_FIELDS_REQUIRED');
        }
        foreach ($this->components->makers() as $known) {
            if (ComponentKey::maker($known) === ComponentKey::maker($maker)) {
                $maker = $known;
                break;
            }
        }
        foreach ($this->components->families($specification) as $known) {
            if (ComponentKey::family($known, $maker) === ComponentKey::family($family, $maker)) {
                $family = $known;
                break;
            }
        }
        $generation = '' === $generation ? null : $generation;
        $model = '' === $model ? null : $model;

        return [
            'CMP_MANUFACTURER' => $maker, 'CMP_FAMILY' => $family, 'CMP_GENERATION' => $generation, 'CMP_MODEL' => $model,
            'CMP_NAME' => ComponentKey::displayName($maker, $family, $generation, $model),
            'CMP_KEY' => ComponentKey::of($maker, $family, $generation, $model),
        ];
    }

    /** A second spelling of a component is refused, naming the one that exists so the screen can pick it. */
    private function requireFreeKey(int $specification, string $key, ?int $except): void
    {
        $existing = $this->components->idByKey($specification, $key, $except);
        if (null === $existing) {
            return;
        }
        $row = $this->required($existing);
        if (null !== $row['CMP_MERGED_INTO']) {
            throw ErrorDominio::conflicto('COMPONENT_ALREADY_EXISTS:'.(int) $row['CMP_MERGED_INTO']);
        }

        throw ErrorDominio::conflicto((1 === (int) $row['CMP_ACTIVE'] ? 'COMPONENT_ALREADY_EXISTS:' : 'COMPONENT_INACTIVE:').$existing);
    }

    private function requireGlobalScope(): void
    {
        if ($this->scope->actual()?->restringido()) {
            throw ErrorDominio::prohibido('CATALOG_MERGE_REQUIRES_GLOBAL_SCOPE');
        }
    }

    /** @return array<string, mixed> */
    private function locked(int $id): array
    {
        $this->components->lock($id) || throw ErrorDominio::noEncontrado('COMPONENT_NOT_FOUND');

        return $this->required($id);
    }

    /** @return array<string, mixed> */
    private function required(int $id): array
    {
        return $this->components->find($id) ?? throw ErrorDominio::noEncontrado('COMPONENT_NOT_FOUND');
    }

    /**
     * @param array<string, mixed> $r
     *
     * @return array<string, mixed>
     */
    private static function toApi(array $r): array
    {
        return [
            'id' => (int) $r['CMP_COMPONENT'], 'specification_type' => (int) $r['CMP_TES_SPECIFICATION_TYPE'], 'specification_name' => $r['SPEC_NAME'],
            'manufacturer' => $r['CMP_MANUFACTURER'], 'family' => $r['CMP_FAMILY'], 'generation' => $r['CMP_GENERATION'], 'model' => $r['CMP_MODEL'],
            'name' => $r['CMP_NAME'], 'active' => 1 === (int) $r['CMP_ACTIVE'],
            'merged_into' => null === $r['CMP_MERGED_INTO'] ? null : (int) $r['CMP_MERGED_INTO'],
            'assets' => (int) $r['ASSETS'], 'models' => (int) $r['MODELS'], 'row_version' => (int) $r['ROW_VERSION'],
        ];
    }
}
