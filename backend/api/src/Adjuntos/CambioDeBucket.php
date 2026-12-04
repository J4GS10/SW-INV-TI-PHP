<?php

declare(strict_types=1);

namespace App\Adjuntos;

use App\Adjuntos\Infrastructure\AdjuntosStore;
use App\Config\Ajustes;
use App\Db\Transaccion;
use App\Repositorio\GobiernoRepositorio;

/**
 * Moves the attachment records from one bucket to the configured one (S3_BUCKET) once their binaries were copied
 * there (herramientas/migrar_bucket.sh). Nothing changes unless every binary is in the new bucket with the same
 * SHA-256 (or, for the oldest ones without a checksum, the same size): a half-copied bucket never gets used.
 */
final readonly class CambioDeBucket
{
    public function __construct(
        private AdjuntosStore $store,
        private Almacenes $almacenes,
        private Transaccion $transaccion,
        private GobiernoRepositorio $gobierno,
        private Ajustes $ajustes,
    ) {
    }

    public function destino(): string
    {
        return $this->ajustes->s3Bucket;
    }

    /**
     * Reads every binary from the new bucket and compares it with what the record says.
     *
     * @return array{total: int, verificados: int, problemas: list<string>} a problem: "<object key>: <what is wrong>"
     */
    public function verificar(string $desde): array
    {
        $this->exigirOtroBucket($desde);
        $almacen = $this->almacenes->de(AlmacenS3::NOMBRE);
        $filas = $this->store->enBucket($desde);
        $problemas = [];
        foreach ($filas as $fila) {
            $clave = Adjuntos::clave($fila);
            try {
                $contenido = $almacen->leer($clave, $this->destino());
            } catch (AlmacenNoDisponible $e) {
                $problemas[] = "{$clave}: no está en {$this->destino()} ({$e->getMessage()})";
                continue;
            }
            $esperado = strtolower(trim((string) ($fila['ADJ_Checksum_SHA256'] ?? '')));
            if ('' !== $esperado) {
                if (!hash_equals($esperado, hash('sha256', $contenido))) {
                    $problemas[] = "{$clave}: el contenido no coincide (SHA-256)";
                }
            } elseif (null !== $fila['ADJ_Tamano_Bytes'] && (int) $fila['ADJ_Tamano_Bytes'] !== \strlen($contenido)) {
                $problemas[] = "{$clave}: el tamaño no coincide";
            }
        }

        return ['total' => \count($filas), 'verificados' => \count($filas) - \count($problemas), 'problemas' => $problemas];
    }

    /**
     * Verifies, and only with every binary in place points the records to the new bucket, in one transaction.
     *
     * @return array{total: int, verificados: int, problemas: list<string>, cambiados: int}
     */
    public function aplicar(string $desde, string $operador): array
    {
        $resultado = $this->verificar($desde);
        if ([] !== $resultado['problemas']) {
            return [...$resultado, 'cambiados' => 0];
        }
        $cambiados = $this->transaccion->ejecutar(function () use ($desde, $operador): int {
            $cambiados = $this->store->cambiarBucket($desde, $this->destino());
            $this->gobierno->registrarAuditoria('UPDATE', 'INV_ADJUNTO', [
                'accion' => 'CAMBIO_DE_BUCKET', 'desde' => $desde, 'hacia' => $this->destino(), 'adjuntos' => $cambiados, 'operador' => $operador,
            ]);

            return $cambiados;
        });

        return [...$resultado, 'cambiados' => $cambiados];
    }

    private function exigirOtroBucket(string $desde): void
    {
        if ('' === trim($desde) || $desde === $this->destino()) {
            throw new \InvalidArgumentException("El bucket de origen debe ser otro que el configurado ({$this->destino()}).");
        }
    }
}
