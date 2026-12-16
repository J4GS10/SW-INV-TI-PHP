<?php

declare(strict_types=1);

namespace App\Ubicacion;

use App\Crud\Operaciones;
use App\Db\Transaccion;
use App\Dominio\ErrorDominio;
use App\Dominio\Origen;
use App\Seguridad\Alcance;
use App\Ubicacion\Infrastructure\ConsultasUbicacion;

/**
 * Creates a site in one step from what people know about it: country, region, city and name. The places that already
 * exist are reused and the missing ones are created, all or nothing. A new installation has no sites.
 */
final readonly class SiteSetup
{
    public function __construct(
        private ConsultasUbicacion $places,
        private Operaciones $crud,
        private Transaccion $transaction,
        private Alcance $scope,
    ) {
    }

    /**
     * @param array{country: string, country_name: string, currency: ?string, region: string, city: string, name: string, street: ?string} $site
     *
     * @return array<string, mixed> the site created
     */
    public function create(array $site, Origen $origin): array
    {
        $this->scope->exigirGlobal();

        return $this->transaction->ejecutar(function () use ($site, $origin): array {
            $country = $this->places->countryId($site['country']) ?? $this->crud->crear(Entidades::pais(),
                ['PAI_Nombre' => $site['country_name'], 'PAI_Codigo_ISO' => $site['country'], 'PAI_Moneda' => $site['currency']],
                $origin, ['nombre' => $site['country_name'], 'iso' => $site['country']])['PAI_Pais'];
            $region = $this->places->regionId((int) $country, $site['region']) ?? $this->crud->crear(Entidades::estado(),
                ['EST_Nombre' => $site['region'], 'PAI_Pais' => (int) $country], $origin, ['nombre' => $site['region'], 'pais_id' => (int) $country])['EST_Estado'];
            $city = $this->places->cityId((int) $region, $site['city']) ?? $this->crud->crear(Entidades::municipio(),
                ['MUN_Nombre' => $site['city'], 'EST_Estado' => (int) $region], $origin, ['nombre' => $site['city'], 'estado_id' => (int) $region])['MUN_Municipio'];
            if ($this->crud->repositorio->existeTexto(Entidades::sede(), 'SED_Nombre', $site['name'], null, ' AND t."MUN_Municipio" = :m', ['m' => (int) $city])) {
                throw ErrorDominio::conflicto('SITE_ALREADY_EXISTS');
            }

            return $this->crud->crear(Entidades::sede(), ['SED_Nombre' => $site['name'], 'SED_Direccion_Calle' => $site['street'],
                'SED_Direccion_Numero' => null, 'MUN_Municipio' => (int) $city], $origin, ['nombre' => $site['name']]);
        });
    }
}
