<?php

declare(strict_types=1);

namespace App\Inventario;

use App\Dominio\ErrorDominio;
use App\Dominio\Roles;
use App\Inventario\Infrastructure\Operador;
use App\Crud\Esquema;
use App\Seguridad\Alcance;
use App\Inventario\Infrastructure\FotoCierreMensual;

/**
 * Cierre mensual para Contabilidad: valor del inventario al cierre de un mes y
 * lo que cambió en el mes, por sede y por moneda (no se convierten monedas):
 * activos (saldo inicial, altas, bajas, saldo final), consumibles (último saldo
 * del kardex), licencias vigentes y mantenimientos cerrados.
 */
final readonly class CierreMensual
{
    public function __construct(
        private \App\Dominio\Calendario $calendario,
        private FotoCierreMensual $foto,
        private Alcance $alcance,
        private \App\Repositorio\GobiernoRepositorio $gobierno,
        private \App\Db\Transaccion $transaccion,
        private \App\Repositorio\RoleMailboxes $mailboxes,
        private \App\Correo\Notificador $notificador,
        private Operador $operador,
    ) {
    }

    /** @return array<string, mixed> */
    public function cierre(int $anio, int $mes, ?int $sede): array
    {
        $mesActual = $this->foto->congelado($anio, $mes, $sede)
            ?? [...$this->foto->calcular($anio, $mes, $sede), 'frozen' => false, 'pendientes' => $this->foto->pendientes($sede)];

        return [...$mesActual, 'reopenings' => $this->foto->reaperturas($anio, $mes, $sede)];
    }

    /**
     * Guarda la foto del mes terminado. Nadie la reescribe: un segundo intento se rechaza.
     *
     * @return array<string, mixed>
     */
    public function cerrar(int $anio, int $mes, ?int $sede, string $usuario, ?string $ip): array
    {
        $sede = $this->alcance->exigirSede($sede, requerida: false);
        $fin = (new \DateTimeImmutable(\sprintf('%04d-%02d-01', $anio, $mes)))->modify('last day of this month')->format('Y-m-d');
        if ($fin >= $this->calendario->hoy()) {
            throw ErrorDominio::conflicto('MONTH_NOT_FINISHED');
        }
        $foto = $this->fotoConsistente($anio, $mes, $sede);

        // El cierre y su auditoría se guardan juntos o no se guarda nada. Dos cierres simultáneos
        // del mismo mes y sede: la clave única deja pasar uno y el otro recibe MONTH_ALREADY_CLOSED.
        return $this->transaccion->ejecutar(function () use ($anio, $mes, $sede, $usuario, $ip, $foto): array {
            $this->foto->bloquearCierres();
            $this->exigirMismoAlcance($anio, $mes, $sede);
            if (!$this->foto->guardar($anio, $mes, $sede, $foto, $usuario)) {
                throw ErrorDominio::conflicto('MONTH_ALREADY_CLOSED');
            }
            $this->gobierno->registrarAuditoria('MONTH_END_CLOSE', 'TRC_MONTH_END_CLOSE', ['anio' => $anio, 'mes' => $mes, 'sede' => $sede], $usuario, $ip, sedeId: $sede);

            return (array) $this->foto->congelado($anio, $mes, $sede);
        });
    }

    /**
     * Reabre un mes cerrado (decisión del 2026-12-09: un ADMIN_TI, con motivo). La foto anterior no se borra:
     * queda en el historial del mes con quién la reabrió, cuándo y por qué, y el mes se puede volver a cerrar.
     *
     * @return array<string, mixed> el mes, ya abierto
     */
    public function reabrir(int $anio, int $mes, ?int $sede, string $motivo, string $usuario, ?string $ip): array
    {
        $sede = $this->alcance->exigirSede($sede, requerida: false);
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 10 || mb_strlen($motivo) > 500) {
            throw ErrorDominio::noProcesable('REOPEN_REASON_REQUIRED');
        }
        $this->transaccion->ejecutar(function () use ($anio, $mes, $sede, $motivo, $usuario, $ip): void {
            $this->foto->bloquearCierres();
            if (!$this->foto->reabrir($anio, $mes, $sede, $usuario, $motivo)) {
                throw ErrorDominio::conflicto('MONTH_NOT_CLOSED');
            }
            $this->gobierno->registrarAuditoria('MONTH_END_REOPEN', 'TRC_MONTH_END_CLOSE', ['anio' => $anio, 'mes' => $mes, 'sede' => $sede, 'motivo' => $motivo], $usuario, $ip, sedeId: $sede);
            // Reabrir no necesita a otra persona; por eso se enteran el auditor y los demás administradores de TI.
            $op = $this->operador->de($usuario);
            $para = $this->mailboxes->of([Roles::AUDITOR, Roles::ADMIN_TI], $sede, $usuario);
            $contexto = ['periodo' => \sprintf('%02d/%04d', $mes, $anio), 'sede' => null === $sede ? 'Todas las sedes' : $this->foto->nombreDeSede($sede), 'motivo' => $motivo];
            $this->transaccion->alConfirmar(fn () => $this->notificador->enviar('mes_reabierto', $contexto, $para, copiarAdmins: false, operador: $op['nombre'], rolOperador: $op['rol']));
        });

        return $this->cierre($anio, $mes, $sede);
    }

    /**
     * Foto del mes con todas sus consultas leyendo la base en el mismo instante: una entrega o una
     * baja confirmada a mitad del cálculo no la descuadra. Se calcula en una transacción READ ONLY
     * (lectura consistente de Oracle, sin bloquear a nadie). No se usa SERIALIZABLE: Oracle la
     * aborta con ORA-08177 en cuanto otra sesión confirma un cambio en una fila que luego se
     * escribe (la cadena de auditoría), es decir, fallaría al azar con el sistema en uso.
     *
     * @return array<string, mixed>
     */
    private function fotoConsistente(int $anio, int $mes, ?int $sede): array
    {
        return $this->foto->enUnInstante(function () use ($anio, $mes, $sede): array {
            $this->exigirAbierto($anio, $mes, $sede);

            return $this->foto->calcular($anio, $mes, $sede);
        });
    }

    private function exigirAbierto(int $anio, int $mes, ?int $sede): void
    {
        if (null !== $this->foto->congelado($anio, $mes, $sede)) {
            throw ErrorDominio::conflicto('MONTH_ALREADY_CLOSED');
        }
        $this->exigirMismoAlcance($anio, $mes, $sede);
    }

    /**
     * Un mes se cierra para todas las sedes o sede por sede, no de las dos formas: sumar las dos fotos
     * contaría dos veces el mismo inventario.
     */
    private function exigirMismoAlcance(int $anio, int $mes, ?int $sede): void
    {
        if ($this->foto->cerradoEnOtroAlcance($anio, $mes, $sede)) {
            throw ErrorDominio::conflicto(null === $sede ? 'MONTH_CLOSED_BY_SITE' : 'MONTH_CLOSED_FOR_ALL_SITES');
        }
    }
}
