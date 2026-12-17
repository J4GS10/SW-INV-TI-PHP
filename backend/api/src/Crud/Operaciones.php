<?php

declare(strict_types=1);

namespace App\Crud;

use App\Dominio\AuditDiff;
use App\Crud\Infrastructure\RepositorioEntidad;
use App\Dominio\ErrorDominio;
use App\Dominio\Origen;
use App\Repositorio\GobiernoRepositorio;
use App\Seguridad\UsuarioActual;
use App\Db\Transaccion;

/**
 * Pasos comunes de los CRUD: obtener o 404, comprobar hijos, y escribir con
 * su evento de auditoría en la MISMA transacción (sin auditoría no hay cambio).
 */
final readonly class Operaciones
{
    public function __construct(
        public RepositorioEntidad $repositorio,
        private GobiernoRepositorio $gobierno,
        private UsuarioActual $actual,
        private Transaccion $transaccion,
    ) {
    }

    /** @return array<string, mixed> */
    public function obtenerO404(Entidad $e, int|string $id, string $codigo): array
    {
        return $this->repositorio->obtener($e, $id) ?? throw ErrorDominio::noEncontrado($codigo);
    }

    /** 409 si la tabla hija tiene filas que apuntan al registro. */
    public function sinHijos(string $tablaHija, string $columna, int|string $id, string $codigo): void
    {
        if ($this->repositorio->tieneHijos($tablaHija, $columna, $id)) {
            throw ErrorDominio::conflicto($codigo);
        }
    }

    /**
     * @param array<string, mixed> $datos
     * @param array<string, mixed> $snapshot
     *
     * @return array<string, mixed> registro creado (formato API)
     */
    public function crear(Entidad $e, array $datos, Origen $origen, array $snapshot, ?int $sede = null): array
    {
        return $this->transaccion->ejecutar(function () use ($e, $datos, $origen, $snapshot, $sede): array {
            $id = $this->repositorio->insertar($e, $datos);
            $this->auditar('CREATE', $e->tabla, $snapshot, $origen, $sede);

            return (array) $this->repositorio->obtener($e, $id);
        });
    }

    /**
     * Actualización parcial; el snapshot registra los cambios enviados.
     *
     * @param array<string, mixed>      $cambios
     * @param array<string, mixed>|null $snapshot
     *
     * @return array<string, mixed>
     */
    public function actualizar(Entidad $e, int|string $id, array $cambios, Origen $origen, ?array $snapshot = null, ?int $sede = null): array
    {
        return $this->transaccion->ejecutar(function () use ($e, $id, $cambios, $origen, $snapshot, $sede): array {
            $antes = (array) $this->repositorio->obtener($e, $id);
            $this->repositorio->actualizar($e, $id, $cambios);
            $this->auditar('UPDATE', $e->tabla, $snapshot ?? ['id' => $id, 'cambios' => (object) $cambios, 'diff' => (object) AuditDiff::between($antes, $cambios)], $origen, $sede);

            return (array) $this->repositorio->obtener($e, $id);
        });
    }

    /** @param array<string, mixed> $snapshot */
    public function eliminar(Entidad $e, int|string $id, Origen $origen, array $snapshot, ?int $sede = null): void
    {
        $this->transaccion->ejecutar(function () use ($e, $id, $origen, $snapshot, $sede): void {
            $this->repositorio->eliminar($e, $id);
            $this->auditar('DELETE', $e->tabla, $snapshot, $origen, $sede);
        });
    }

    /** @param array<string, mixed> $snapshot */
    public function auditar(string $accion, string $entidad, array $snapshot, Origen $origen, ?int $sede = null): void
    {
        $this->gobierno->registrarAuditoria($accion, $entidad, $snapshot, $this->actual->usuario()->id,
            $origen->ip, $origen->agente, $sede);
    }
}
