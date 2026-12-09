<?php

declare(strict_types=1);

namespace App\Catalogo\Domain;

/**
 * The single definition of each standard specification: its data type, unit, range and closed list.
 * Asset types are born with them (PlantillaEspecificaciones) and Version20261212000000 brings the existing
 * free-text ones into line, so «16 GB», «16GB» and «16 gb» can no longer be three different answers.
 */
final class StandardSpecifications
{
    public const array RAM_TYPES = ['DDR3', 'DDR3L', 'DDR4', 'DDR5', 'LPDDR4', 'LPDDR4X', 'LPDDR5', 'LPDDR5X'];
    public const array RAM_SPEEDS = ['1333', '1600', '1866', '2133', '2400', '2666', '2933', '3200', '4800', '5200', '5600', '6000', '6400', '7200'];
    public const array DISK_TYPES = ['SSD', 'HDD', 'SSHD', 'eMMC'];
    public const array DISK_INTERFACES = ['SATA', 'M.2 SATA', 'NVMe PCIe 3.0', 'NVMe PCIe 4.0', 'NVMe PCIe 5.0', 'USB'];
    public const array PRINT_TECHNOLOGIES = ['Láser', 'Inyección de tinta', 'Tanque de tinta', 'Térmica', 'Matriz de puntos'];
    public const array NETWORK_SPEEDS = ['100 Mbps', '1 Gbps', '2.5 Gbps', '10 Gbps', 'Wi-Fi 5', 'Wi-Fi 6', 'Wi-Fi 6E', 'Wi-Fi 7'];

    /**
     * name => [data type, unit symbol, min, max, closed list].
     *
     * @var array<string, array{0: string, 1: ?string, 2: int|float|null, 3: int|float|null, 4: list<string>|null}>
     */
    public const array DEFINITIONS = [
        'RAM' => ['NUMBER', 'GB', 1, 4096, null],
        'Tipo de RAM' => ['LIST', null, null, null, self::RAM_TYPES],
        'Velocidad' => ['LIST', 'MHz', null, null, self::RAM_SPEEDS],
        'Almacenamiento' => ['NUMBER', 'GB', 1, 1048576, null],
        'Tipo de disco' => ['LIST', null, null, null, self::DISK_TYPES],
        'Interfaz' => ['LIST', null, null, null, self::DISK_INTERFACES],
        'Procesador' => ['CATALOG', null, null, null, null],
        'Tarjeta Gráfica' => ['CATALOG', null, null, null, null],
        'Sistema Operativo' => ['CATALOG', null, null, null, null],
        'Tamaño Pantalla' => ['NUMBER', 'pulgadas', 1, 200, null],
        'Tecnología de impresión' => ['LIST', null, null, null, self::PRINT_TECHNOLOGIES],
        'Impresión a color' => ['BOOLEAN', null, null, null, null],
        'Contador de páginas' => ['NUMBER', 'páginas', 0, 999999999, null],
        'Dirección IP' => ['IP', null, null, null, null],
        'Dirección MAC' => ['MAC', null, null, null, null],
        'Número de IMEI' => ['IMEI', null, null, null, null],
        'Número de línea' => ['PHONE', null, null, null, null],
        'Puertos' => ['NUMBER', 'puertos', 1, 1024, null],
        'Potencia' => ['NUMBER', 'VA', 1, 1000000, null],
        'Potencia de salida' => ['NUMBER', 'W', 1, 5000, null],
        'Capacidad' => ['NUMBER', 'mAh', 1, 1000000, null],
        'Salud de batería' => ['NUMBER', '%', 0, 100, null],
        'Ciclos de carga' => ['NUMBER', 'ciclos', 0, 100000, null],
        'Memoria de video' => ['NUMBER', 'GB', 1, 512, null],
        'Núcleos' => ['NUMBER', 'núcleos', 1, 1024, null],
        'Frecuencia' => ['NUMBER', 'GHz', 0.1, 10, null],
        'Velocidad de red' => ['LIST', null, null, null, self::NETWORK_SPEEDS],
    ];

    /** @return array{0: string, 1: ?string, 2: int|float|null, 3: int|float|null, 4: list<string>|null}|null */
    public static function of(string $name): ?array
    {
        foreach (self::DEFINITIONS as $standard => $definition) {
            if (0 === strcasecmp($standard, trim($name))) {
                return $definition;
            }
        }

        return null;
    }
}
