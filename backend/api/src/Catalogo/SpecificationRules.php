<?php

declare(strict_types=1);

namespace App\Catalogo;

use App\GoodsReceipt\Domain\SpecificationValue;
use App\Dominio\ErrorDominio;
use App\Catalogo\Domain\StandardSpecifications;
use App\Catalogo\Infrastructure\SpecificationStore;
use App\Seguridad\Alcance;

/** Allowed values per asset type and specification, and the single place where a value is validated. */
final readonly class SpecificationRules
{
    public function __construct(private SpecificationStore $store, private Alcance $scope)
    {
    }

    /** @return list<string> */
    public function options(int $assetType, int $specification): array
    {
        return $this->optionsByType($assetType)[$specification] ?? [];
    }

    /** @return array<int, list<string>> allowed values of an asset type, by specification, in their order */
    public function optionsByType(int $assetType): array
    {
        return $this->store->allowedValues($assetType);
    }

    /** @param list<string> $values */
    public function replaceOptions(int $assetType, int $specification, array $values): void
    {
        $this->store->clearAllowedValues($assetType, $specification);
        // A catalog specification takes its options from the master catalog: no list of its own is kept.
        if ('CATALOG' === ($this->store->specificationType($specification)['dataType'] ?? null)) {
            return;
        }
        $seen = [];
        $atomic = array_merge(...array_map(SpecificationValue::splitList(...), $values));
        foreach ($atomic as $order => $value) {
            $key = mb_strtolower($value);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $this->store->addAllowedValue($assetType, $specification, mb_substr($value, 0, 255), ($order + 1) * 10);
        }
    }

    public function removeOptionsOfType(int $assetType): void
    {
        $this->store->clearAllowedValues($assetType);
    }

    /**
     * @return string the value as it must be stored
     *
     * @throws ErrorDominio 422 with the reason, the same codes the screens show while typing
     */
    public function normalize(int $assetType, int $specification, string $value): string
    {
        $type = $this->store->specificationType($specification) ?? throw ErrorDominio::noEncontrado('SPECIFICATION_TYPE_NOT_FOUND');
        try {
            // A catalog value is checked against the whole master catalog, even on an asset whose type does not list
            // that specification (it can still be added from the asset's own sheet).
            $options = 'CATALOG' === $type['dataType'] ? $this->store->catalogNames($specification) : $this->options($assetType, $specification);
            // A list added from the sheet of an asset whose type has no list of its own: what other types allow,
            // or else the standard list. A closed list never becomes free text.
            if ('LIST' === $type['dataType'] && [] === $options) {
                $options = $this->store->allowedValuesOfAnyType($specification) ?: (StandardSpecifications::of($type['name'])[4] ?? []);
            }

            return SpecificationValue::normalize($type['dataType'], $type['min'], $type['max'], $options, $value);
        } catch (\InvalidArgumentException $e) {
            throw ErrorDominio::noProcesable($e->getMessage());
        }
    }

    /**
     * The value of one asset: besides its format, an IP, MAC or IMEI may not be repeated by another asset still in
     * service (the MAC, the IMEI and the phone line in the whole company; the IP within the site, whose network is its own).
     *
     * @param string|null $asset the asset being written, which may keep its own value; null when it is being created
     *
     * @throws ErrorDominio 422 with the reason; 409 MAC_ADDRESS_ALREADY_EXISTS, IP_ADDRESS_ALREADY_EXISTS or IMEI_ALREADY_EXISTS
     */
    public function normalizeForAsset(int $assetType, int $specification, string $value, ?string $asset, ?int $site): string
    {
        $normal = $this->normalize($assetType, $specification, $value);
        $dataType = $this->store->specificationType($specification)['dataType'] ?? 'TEXT';
        if (\in_array($dataType, SpecificationValue::PER_UNIT, true)) {
            $siteOnly = 'IP' === $dataType ? $site : null;
            // Elevated: a repeated MAC in a site this user does not see is still a repeated MAC.
            if ($this->scope->elevado(fn (): bool => $this->store->valueInUse($specification, $normal, $asset, $siteOnly))) {
                throw ErrorDominio::conflicto(match ($dataType) {
                    'IP' => 'IP_ADDRESS_ALREADY_EXISTS',
                    'MAC' => 'MAC_ADDRESS_ALREADY_EXISTS',
                    'PHONE' => 'PHONE_LINE_ALREADY_EXISTS',
                    default => 'IMEI_ALREADY_EXISTS',
                });
            }
        }

        return $normal;
    }

    /** Whether the specification identifies one unit (IP, MAC, IMEI): it is never a factory value of a model. */
    public function isPerUnit(int $specification): bool
    {
        return \in_array($this->store->specificationType($specification)['dataType'] ?? 'TEXT', SpecificationValue::PER_UNIT, true);
    }
}
