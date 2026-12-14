<?php

declare(strict_types=1);

namespace App\Inventario;

use App\Accounting\Application\AssetTransfers;
use App\Crud\Operaciones;
use App\Db\Transaccion;
use App\Dominio\ErrorDominio;
use App\Dominio\Ident;
use App\Dominio\NationalId;
use App\Dominio\Origen;
use App\Dominio\Usuario;
use App\Organizacion\Infrastructure\OrganizacionStore;
use App\Organizacion\Infrastructure\PersonMergeStore;
use App\Organizacion\Personas;

/**
 * Somebody stops working in one country and goes on in another: the same person, with one file. The current job becomes a
 * previous one (with its employee code and its document) and the new one starts at a site of the other country.
 *
 * What they have in custody is decided one by one: it stays with the country that owns it, or it is transferred to the new
 * site, which is an ordinary transfer (App\Inventario\Movimientos) with its movement and its kardex, at the price the sites
 * agree (App\Accounting\Application\AssetTransfers), which stays in the history of the asset.
 *
 * @phpstan-type Transfer array{asset: string, basis: ?string, amount: ?string, currency: ?string}
 */
final readonly class CountryChange
{
    public function __construct(
        private Personas $people,
        private PersonMergeStore $store,
        private OrganizacionStore $sites,
        private Movimientos $movements,
        private ReglasCustodia $custody,
        private AssetTransfers $transfers,
        private Operaciones $crud,
        private Transaccion $transaction,
    ) {
    }

    /**
     * @param string                                                                                            $person hex
     * @param array{site: int, started_on: string, employee_code: ?string, area: ?int, transfer: list<Transfer>} $job    `transfer`: assets (hex) that go to `area`, of the new site
     * @param string                                                                                            $today  YYYY-MM-DD, in the organization's time zone
     *
     * @return array{person: array<string, mixed>, transferred: int, kept: int}
     */
    public function change(string $person, array $job, ?NationalId $document, string $today, Usuario $requester, Origen $origin): array
    {
        return $this->transaction->ejecutar(function () use ($person, $job, $document, $today, $requester, $origin): array {
            $this->people->visible($person);
            $current = $this->store->person($person) ?? throw ErrorDominio::conflicto('PERSON_MERGED');
            if (1 !== (int) $current['PER_Estado']) {
                throw ErrorDominio::invalido('PERSON_INACTIVE');
            }
            $country = $this->sites->countryOfSite($job['site']);
            if (null === $current['PER_PAI_Country'] || null === $country || (int) $current['PER_PAI_Country'] === $country) {
                throw ErrorDominio::conflicto('COUNTRY_CHANGE_SAME_COUNTRY');
            }
            $since = null === $current['PER_Employed_Since'] ? null : substr((string) $current['PER_Employed_Since'], 0, 10);
            $endedOn = new \DateTimeImmutable($job['started_on'])->modify('-1 day')->format('Y-m-d');
            if ($job['started_on'] > $today || (null !== $since && $endedOn < $since)) {
                throw ErrorDominio::noProcesable('COUNTRY_CHANGE_DATE_INVALID');
            }
            $held = array_map(static fn (array $m): string => Ident::aHex((string) $m['ACT_Activo']), $this->movements->asignacionesDe($person));
            $agreements = array_column($job['transfer'], null, 'asset');
            $transfer = array_map(strval(...), array_keys($agreements));
            if ([] !== array_diff($transfer, $held)) {
                throw ErrorDominio::conflicto('COUNTRY_CHANGE_ASSET_NOT_IN_CUSTODY');
            }
            if ([] !== $transfer && (null === $job['area'] || $this->custody->sedeDeDestino($job['area']) !== $job['site'])) {
                throw ErrorDominio::noProcesable('COUNTRY_CHANGE_AREA_REQUIRED');
            }

            $this->store->addPreviousEmployment($person, $person, true, true, $requester->id, $endedOn);
            // The code and the document belong to the job that ends: the new one has its own, or none yet.
            $this->people->cambiar($person, ['SED_Sede' => $job['site'], 'PER_Employee_Code' => $job['employee_code']], $origin,
                $document ?? (null === $current['PER_National_Id_Hash'] ? false : null));
            $this->store->startEmployment($person, $job['started_on']);
            $prices = [];
            foreach ($transfer as $asset) {
                $owner = $this->transfers->siteOf($asset);
                // What already belongs to that country only changes hands: there is nobody to pay.
                $price = null === $owner || $this->sites->countryOfSite($owner) === $country ? null : $this->price($asset, $agreements[$asset], $today);
                $movement = $this->movements->transferir(['ACT_Activo' => $asset, 'PER_Persona_Destino' => $person, 'ARE_Area_Destino' => $job['area'],
                    'MOV_Motivo' => 'Cambio de país'], $requester->id, $origin->ip, $price);
                if (null !== $price) {
                    $this->transfers->record($asset, Ident::aHex((string) $movement['MOV_Movimiento']), $owner, $job['site'], $today, $price, $requester->id);
                    $prices[] = ['activo' => Ident::aTexto($asset), 'base' => $price['basis'], 'precio' => $price['amount'], 'moneda' => $price['currency'],
                        'costo' => $price['cost'], 'valor_neto' => $price['book_value']];
                }
            }
            $this->crud->auditar('COUNTRY_CHANGE', 'INV_PERSONA', ['id' => Ident::aTexto($person), 'pais_anterior' => $current['PAI_Nombre'],
                'sede_anterior' => $current['SED_Nombre'], 'codigo_anterior' => $current['PER_Employee_Code'], 'documento_anterior' => $current['PER_National_Id_Hint'],
                'sede' => $job['site'], 'codigo' => $job['employee_code'], 'desde' => $job['started_on'],
                'activos_trasladados' => array_map(Ident::aTexto(...), $transfer), 'precios_acordados' => $prices,
                'activos_en_origen' => array_map(Ident::aTexto(...), array_values(array_diff($held, $transfer)))], $origin, $job['site']);

            return ['person' => $this->people->visible($person), 'transferred' => \count($transfer), 'kept' => \count($held) - \count($transfer)];
        });
    }

    /**
     * @param Transfer $agreement
     *
     * @return array{basis: string, amount: string, currency: string, cost: ?string, book_value: ?string, value_currency: ?string}
     */
    private function price(string $asset, array $agreement, string $today): array
    {
        $basis = $agreement['basis'] ?? throw ErrorDominio::noProcesable('TRANSFER_PRICE_REQUIRED');

        return $this->transfers->price($asset, ['basis' => $basis, 'amount' => $agreement['amount'], 'currency' => $agreement['currency']], new \DateTimeImmutable($today));
    }
}
