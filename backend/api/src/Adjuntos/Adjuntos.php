<?php

declare(strict_types=1);

namespace App\Adjuntos;

use App\Adjuntos\Subida;
use App\Config\Ajustes;
use App\Db\Transaccion;
use App\Dominio\Ident;
use App\Dominio\Reloj;
use App\Dominio\Roles;
use App\Dominio\ErrorDominio;
use App\Dominio\Usuario;
use App\Inventario\Activos;
use App\Repositorio\GobiernoRepositorio;
use App\Adjuntos\Infrastructure\AdjuntosStore;
use Psr\Log\LoggerInterface;

/**
 * Adjuntos de activos, ingresos, licencias y eventos del kardex (factura, foto, acta firmada…).
 *
 * - Extensión en lista blanca, tamaño y firma del contenido se validan ANTES de escribir.
 * - El nombre almacenado sale de un UUID, nunca del nombre del cliente.
 * - El binario se escribe antes que la fila: si la fila o la auditoría fallan, el
 *   binario se borra (compensación). Al eliminar, el binario se borra después del commit.
 */
final readonly class Adjuntos
{
    public function __construct(
        private AdjuntosStore $store,
        private Almacenes $almacenes,
        private Activos $activos,
        private \App\GoodsReceipt\Infrastructure\GoodsReceiptRepository $goodsReceipts,
        private GobiernoRepositorio $gobierno,
        private Transaccion $transaccion,
        private Ajustes $ajustes,
        private LoggerInterface $logger,
        private \App\Db\LogicalDelete $borrado,
    ) {
    }

    /** @return list<array<string, mixed>> AdjuntoResponse, del más reciente al más antiguo */
    public function listar(Dueno $dueno, ?Usuario $lector = null): array
    {
        $this->exigirDueno($dueno);
        $filas = $this->store->deDueno($dueno->tipo->columna(), $dueno->id);
        if (null !== $lector) {
            $filas = array_values(array_filter($filas, static fn (array $f): bool => !self::reservada($f, $lector)));
        }

        return array_map(self::aApi(...), $filas);
    }

    /** @return array<string, mixed> AdjuntoResponse */
    public function subir(Dueno $dueno, Subida $subida, ?string $categoria, ?string $descripcion, string $usuario, ?string $ip): array
    {
        $this->exigirDueno($dueno);
        $categoria = $this->categoriaValida($categoria ?? $dueno->tipo->categoriaPorDefecto());
        $original = TiposArchivo::sanearNombre($subida->nombre);
        $extension = TiposArchivo::extension($original);
        if (!\in_array($extension, $this->ajustes->extensionesPermitidas, true)) {
            throw ErrorDominio::invalido('FILE_TYPE_NOT_ALLOWED');
        }
        $contenido = $subida->contenido;
        if (\strlen($contenido) > $this->ajustes->adjuntoMaxMb * 1024 * 1024) {
            throw ErrorDominio::demasiadoGrande('FILE_TOO_LARGE_MAX_MB:'.$this->ajustes->adjuntoMaxMb);
        }
        if ('' === $contenido) {
            throw ErrorDominio::invalido('EMPTY_FILE');
        }
        // Un .exe renombrado a .pdf o un HTML guardado como .jpg se rechazan; el MIME lo decide el servidor.
        if (!TiposArchivo::contenidoCoincide($extension, $contenido)) {
            throw ErrorDominio::invalido('FILE_CONTENT_MISMATCH');
        }
        $mime = TiposArchivo::mime($extension);
        $almacenado = bin2hex(random_bytes(16)).$extension;
        $almacen = $this->almacenes->actual();
        try {
            $objeto = $almacen->guardar("{$dueno->tipo->value}/{$dueno->idEnRuta()}/{$almacenado}", $contenido, $mime);
        } catch (AlmacenNoDisponible $e) {
            throw ErrorDominio::noDisponible($e->getMessage());
        }

        try {
            $id = $this->transaccion->ejecutar(function () use ($dueno, $objeto, $original, $almacenado, $mime, $categoria, $descripcion, $usuario, $ip): string {
                $id = Ident::nuevo();
                $this->store->insertar([
                    'ADJ_Adjunto' => $id, 'ADJ_Nombre_Original' => $original, 'ADJ_Nombre_Almacenado' => $almacenado,
                    'ADJ_Storage_Backend' => $objeto->backend, 'ADJ_Bucket' => $objeto->bucket, 'ADJ_Object_Key' => $objeto->clave,
                    'ADJ_Checksum_SHA256' => $objeto->sha256, 'ADJ_Tipo_MIME' => $mime, 'ADJ_Tamano_Bytes' => $objeto->tamano,
                    'ADJ_Categoria' => $categoria, 'ADJ_Descripcion' => $descripcion, 'ADJ_Fecha_Subida' => Reloj::aBd(Reloj::ahora()),
                    'USU_Usuario' => $usuario, $dueno->tipo->columna() => $dueno->id,
                ]);
                $this->gobierno->registrarAuditoria('CREATE', 'INV_ADJUNTO', ['dueno' => $dueno->tipo->value.':'.$dueno->idEnRuta(),
                    'nombre' => mb_substr($original, 0, 255), 'categoria' => $categoria, 'tamano' => $objeto->tamano], $usuario, $ip);

                return $id;
            });
        } catch (\Throwable $e) {
            // El binario quedó escrito antes que la fila: se compensa para no dejar huérfanos.
            $this->borrarBinario($almacen, $objeto->clave, $objeto->bucket, 'storage.compensation_failed');
            throw $e;
        }

        return self::aApi($this->filaO404($id));
    }

    /**
     * Fila y contenido para descargar. El permiso es el del dueño; si el rol no lo
     * tiene, 404 (sin indicios de que el archivo existe).
     *
     * @return array{0: array<string, mixed>, 1: string}
     */
    public function descargar(string $id, Usuario $lector): array
    {
        $fila = $this->filaO404($id);
        if (!$lector->alcanza(TipoDueno::deFila($fila)->lectores(), ...TipoDueno::deFila($fila)->functions()) || self::reservada($fila, $lector)) {
            throw ErrorDominio::noEncontrado('ATTACHMENT_NOT_FOUND');
        }
        $backend = $fila['ADJ_Storage_Backend'] ?? AlmacenLocal::NOMBRE;
        try {
            $contenido = $this->almacenes->de($backend)->leer(self::clave($fila), $fila['ADJ_Bucket']);
        } catch (AlmacenNoDisponible $e) {
            throw AlmacenNoDisponible::ARCHIVO_FALTANTE === $e->getMessage() && AlmacenLocal::NOMBRE === $backend
                ? ErrorDominio::yaNoExiste($e->getMessage())
                : ErrorDominio::noDisponible($e->getMessage());
        }

        return [$fila, $contenido];
    }

    /**
     * El acta firmada de un equipo lleva el nombre y la firma de quien lo recibió: no la abre quien no ve personas.
     *
     * @param array<string, mixed> $fila
     */
    private static function reservada(array $fila, Usuario $lector): bool
    {
        return 'acta' === $fila['ADJ_Categoria'] && \in_array($lector->rol, Roles::SIN_PERSONAS, true)
            && \in_array(TipoDueno::deFila($fila), [TipoDueno::Activo, TipoDueno::Evento], true);
    }

    public function eliminar(string $id, string $usuario, ?string $ip): void
    {
        $this->transaccion->ejecutar(function () use ($id, $usuario, $ip): void {
            $fila = $this->filaO404($id);
            // Borrado lógico: la fila se archiva y el archivo se conserva en el almacén (historial y respaldos).
            $this->borrado->archive('INV_ADJUNTO', 'ADJ_Adjunto', $id);
            $this->gobierno->registrarAuditoria('DELETE', 'INV_ADJUNTO', ['id' => Ident::aTexto($id), 'nombre' => $fila['ADJ_Nombre_Original']], $usuario, $ip);
        });
    }

    /** @return array<string, mixed> */
    private function filaO404(string $id): array
    {
        return $this->store->porId($id) ?? throw ErrorDominio::noEncontrado('ATTACHMENT_NOT_FOUND');
    }

    private function exigirDueno(Dueno $dueno): void
    {
        match ($dueno->tipo) {
            TipoDueno::Activo => $this->activos->filaO404((string) $dueno->id),
            TipoDueno::Ingreso => null !== $this->goodsReceipts->find((int) $dueno->id) || throw ErrorDominio::noEncontrado('GOODS_RECEIPT_NOT_FOUND'),
            TipoDueno::Licencia => $this->store->existeLicencia($dueno->id)
                || throw ErrorDominio::noEncontrado('LICENSE_NOT_FOUND'),
            TipoDueno::Evento => $this->store->existeEvento((int) $dueno->id)
                || throw ErrorDominio::noEncontrado('KARDEX_EVENT_NOT_FOUND'),
        };
    }

    /** Código del catálogo de tipos de evidencia activos (los de sistema van en minúscula). */
    private function categoriaValida(string $categoria): string
    {
        $validos = $this->store->categoriasValidas();
        $categoria = trim($categoria) ?: 'otro';
        if (!\in_array($categoria, $validos, true) && \in_array(strtolower($categoria), $validos, true)) {
            $categoria = strtolower($categoria);
        }

        return \in_array($categoria, $validos, true) ? $categoria : throw ErrorDominio::invalido('INVALID_ATTACHMENT_CATEGORY');
    }

    private function borrarBinario(Almacen $almacen, string $clave, ?string $bucket, string $evento): void
    {
        try {
            $almacen->borrar($clave, $bucket);
        } catch (AlmacenNoDisponible $e) {
            $this->logger->error($evento, ['object_key' => $clave, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Clave del objeto; los adjuntos antiguos no la guardaban y se deduce del dueño.
     *
     * @param array<string, mixed> $f
     */
    public static function clave(array $f): string
    {
        if (null !== $f['ADJ_Object_Key'] && '' !== $f['ADJ_Object_Key']) {
            return (string) $f['ADJ_Object_Key'];
        }
        $tipo = TipoDueno::deFila($f);
        $dueno = TipoDueno::Activo === $tipo ? Ident::aTexto((string) $f['ACT_Activo']) : (string) (int) $f[$tipo->columna()];

        return "{$tipo->value}/{$dueno}/{$f['ADJ_Nombre_Almacenado']}";
    }

    /**
     * @param array<string, mixed> $f
     *
     * @return array<string, mixed> AdjuntoResponse
     */
    private static function aApi(array $f): array
    {
        $entero = static fn (mixed $v): ?int => null === $v ? null : (int) $v;
        $uuid = static fn (mixed $v): ?string => null === $v ? null : Ident::aTexto((string) $v);

        return [
            'ADJ_Adjunto' => Ident::aTexto((string) $f['ADJ_Adjunto']),
            'ADJ_Nombre_Original' => $f['ADJ_Nombre_Original'],
            'ADJ_Tipo_MIME' => $f['ADJ_Tipo_MIME'],
            'ADJ_Tamano_Bytes' => (int) $f['ADJ_Tamano_Bytes'],
            'ADJ_Categoria' => $f['ADJ_Categoria'],
            'ADJ_Descripcion' => $f['ADJ_Descripcion'],
            'ADJ_Fecha_Subida' => Reloj::iso(Reloj::desdeBd((string) $f['ADJ_Fecha_Subida'])),
            'ACT_Activo' => $uuid($f['ACT_Activo']),
            'LIC_Licencia' => $entero($f['LIC_Licencia']),
            'KDX_Evento' => $entero($f['KDX_Evento'] ?? null),
            'USU_Usuario' => $uuid($f['USU_Usuario']),
        ];
    }
}
