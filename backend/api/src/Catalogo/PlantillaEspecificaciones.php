<?php

declare(strict_types=1);

namespace App\Catalogo;

use App\Catalogo\Domain\StandardSpecifications;
use App\Catalogo\Infrastructure\SpecificationStore;

/**
 * Especificaciones por tipo de activo: un tipo sin ninguna configurada recibe
 * la plantilla de su nombre o, si no hay, la de su clase (p. ej. impresora →
 * tecnología, color, IP). Nunca pisa lo que el usuario armó. El tipo de dato,
 * la unidad, el rango y la lista cerrada salen de StandardSpecifications.
 */
final readonly class PlantillaEspecificaciones
{
    /** (especificación, obligatoria) por nombre de tipo. */
    private const array POR_TIPO = [
        'laptop' => [['Procesador', true], ['RAM', true], ['Tipo de RAM', false], ['Almacenamiento', true], ['Tipo de disco', false],
            ['Tarjeta Gráfica', false], ['Sistema Operativo', false], ['Dirección MAC', false]],
        'desktop' => [['Procesador', true], ['RAM', true], ['Tipo de RAM', false], ['Almacenamiento', true], ['Tipo de disco', false],
            ['Tarjeta Gráfica', false], ['Sistema Operativo', false], ['Dirección MAC', false]],
        'monitor' => [['Tamaño Pantalla', false]],
        'ups' => [['Potencia', false]],
    ];

    /**
     * Componentes por palabra del nombre («Memoria DDR5», «Disco NVMe 1 TB», «Batería de laptop»…):
     * el tipo nace con lo que se pregunta de esa pieza. Gana la primera palabra que aparezca.
     */
    private const array POR_PALABRA = [
        ['palabras' => ['ram', 'memoria'], 'specs' => [['RAM', true], ['Tipo de RAM', true], ['Velocidad', false]]],
        ['palabras' => ['disco', 'ssd', 'hdd', 'nvme', 'almacenamiento'], 'specs' => [['Almacenamiento', true], ['Tipo de disco', true], ['Interfaz', false]]],
        ['palabras' => ['bater'], 'specs' => [['Capacidad', false], ['Salud de batería', false], ['Ciclos de carga', false]]],
        ['palabras' => ['gráfica', 'grafica', 'gpu', 'video'], 'specs' => [['Tarjeta Gráfica', true], ['Memoria de video', false]]],
        ['palabras' => ['procesador', 'cpu'], 'specs' => [['Procesador', true], ['Núcleos', false], ['Frecuencia', false]]],
        ['palabras' => ['fuente', 'cargador', 'adaptador de corriente'], 'specs' => [['Potencia de salida', true]]],
        ['palabras' => ['tarjeta de red', 'wifi', 'wi-fi', 'ethernet'], 'specs' => [['Velocidad de red', false], ['Dirección MAC', false]]],
    ];

    /** (especificación, obligatoria) por clase. */
    private const array POR_CLASE = [
        'COMPUTO' => [['Procesador', true], ['RAM', true], ['Tipo de RAM', false], ['Almacenamiento', true], ['Tipo de disco', false],
            ['Tarjeta Gráfica', false], ['Sistema Operativo', false], ['Dirección MAC', false]],
        'MOVIL' => [['Número de IMEI', true], ['Número de línea', false], ['Sistema Operativo', false], ['Almacenamiento', false]],
        'IMPRESION' => [['Tecnología de impresión', true], ['Impresión a color', true], ['Dirección IP', false],
            ['Dirección MAC', false], ['Contador de páginas', false]],
        'RED' => [['Dirección IP', false], ['Dirección MAC', false], ['Puertos', false], ['Firmware', false]],
        'ENERGIA' => [['Potencia', true]],
        'AUDIOVISUAL' => [['Tamaño Pantalla', false], ['Dirección IP', false]],
    ];

    public function __construct(private SpecificationStore $store)
    {
    }

    /** Aplica la plantilla al tipo si aún no tiene especificaciones. Devuelve cuántas creó. */
    public function aplicar(int $tipoId): int
    {
        $tipo = $this->store->assetType($tipoId);
        if (null === $tipo || $this->store->hasSpecifications($tipoId)) {
            return 0;
        }
        $especificaciones = self::POR_TIPO[mb_strtolower(trim($tipo['TAC_Nombre']))] ?? [];
        if ([] === $especificaciones && 'COMPONENTE' === $tipo['TAC_Clase']) {
            $especificaciones = self::porPalabra($tipo['TAC_Nombre']);
        }
        if ([] === $especificaciones) {
            $especificaciones = self::POR_CLASE[$tipo['TAC_Clase']] ?? [];
        }

        $creadas = 0;
        foreach ($especificaciones as $orden => [$nombre, $obligatoria]) {
            $tes = $this->tipoEspecificacion($nombre);
            if (!$this->store->uses($tipoId, $tes)) {
                $this->store->addToAssetType($tipoId, $tes, $obligatoria, ($orden + 1) * 10);
                // A closed list is kept per asset type: it starts with the standard one when the specification is a list.
                if ('LIST' === ($this->store->specificationType($tes)['dataType'] ?? null)) {
                    foreach (StandardSpecifications::of($nombre)[4] ?? [] as $posicion => $valor) {
                        $this->store->addAllowedValue($tipoId, $tes, $valor, ($posicion + 1) * 10);
                    }
                }
                ++$creadas;
            }
        }

        return $creadas;
    }

    /** @return list<array{0: string, 1: bool}> */
    private static function porPalabra(string $nombre): array
    {
        $texto = mb_strtolower($nombre);
        foreach (self::POR_PALABRA as $plantilla) {
            foreach ($plantilla['palabras'] as $palabra) {
                if (preg_match('/(^|[^\p{L}])'.preg_quote($palabra, '/').'/u', $texto)) {
                    return $plantilla['specs'];
                }
            }
        }

        return [];
    }

    /** Tipo de especificación por nombre (sin distinguir mayúsculas); se crea con su definición estándar si no existe. */
    private function tipoEspecificacion(string $nombre): int
    {
        $tes = $this->store->specificationTypeByName($nombre);
        if (null !== $tes) {
            return $tes;
        }
        [$tipoDato, $unidad, $minimo, $maximo] = StandardSpecifications::of($nombre) ?? ['TEXT', null, null, null, null];
        $this->store->createSpecificationType($nombre, $tipoDato, $unidad, $minimo, $maximo);

        return (int) $this->store->specificationTypeByName($nombre);
    }
}
