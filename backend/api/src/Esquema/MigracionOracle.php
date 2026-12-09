<?php

declare(strict_types=1);

namespace App\Esquema;

use Doctrine\Migrations\AbstractMigration;

/**
 * Base de las migraciones posteriores a la línea base: DDL que se puede repetir.
 *
 * En Oracle cada sentencia DDL confirma por su cuenta, así que una migración cortada a la mitad (reinicio,
 * corte de luz, tiempo de espera) deja aplicadas sus primeras sentencias sin quedar registrada. Al repetirla,
 * la primera de ellas fallaría («ya existe», «no existe») y el migrador quedaría detenido para siempre.
 *
 * Aquí cada DDL estructural va dentro de un bloque PL/SQL que ignora SOLO el error que significa «esto ya
 * estaba hecho» para esa clase de sentencia (crear lo que ya existe, borrar lo que ya no está). Cualquier
 * otro error se propaga igual que antes. Las sentencias con parámetros (datos) no se tocan.
 *
 * Los traslados de datos que dependen del orden (copiar una columna y luego borrarla) no se pueden repetir
 * en general: para eso está el respaldo verificado previo a cada despliegue (herramientas/desplegar.sh).
 */
abstract class MigracionOracle extends AbstractMigration
{
    /**
     * @param array<int|string, mixed> $params
     * @param array<int|string, mixed> $types
     */
    protected function addSql(string $sql, array $params = [], array $types = []): void
    {
        $sqlFinal = [] === $params ? self::repetible($sql) : $sql;
        parent::addSql($sqlFinal, $params, $types);
    }

    /** La sentencia, envuelta para que repetirla no falle si ya se había aplicado; si no aplica, tal cual. */
    public static function repetible(string $sql): string
    {
        $codigos = self::codigosYaAplicado($sql);
        if ([] === $codigos) {
            return $sql;
        }

        return "BEGIN EXECUTE IMMEDIATE '".str_replace("'", "''", trim($sql))."'; "
            .'EXCEPTION WHEN OTHERS THEN IF SQLCODE NOT IN ('.implode(', ', $codigos).') THEN RAISE; END IF; END;';
    }

    /**
     * Errores de Oracle que, para esta clase de sentencia, significan «ya estaba aplicada».
     *
     * @return list<int>
     */
    public static function codigosYaAplicado(string $sql): array
    {
        $s = (string) preg_replace('/\s+/', ' ', strtoupper(trim($sql)));

        return match (true) {
            // ORA-00955: nombre ya usado por un objeto existente.
            str_starts_with($s, 'CREATE TABLE '), str_starts_with($s, 'CREATE SEQUENCE ') => [-955],
            // ORA-01408: esa lista de columnas ya tiene índice.
            str_starts_with($s, 'CREATE INDEX '), str_starts_with($s, 'CREATE UNIQUE INDEX '),
            str_starts_with($s, 'CREATE BITMAP INDEX ') => [-955, -1408],
            // ORA-00942: la tabla no existe; ORA-01418: el índice no existe; ORA-02289: la secuencia no existe.
            str_starts_with($s, 'DROP TABLE ') => [-942],
            str_starts_with($s, 'DROP INDEX ') => [-1418],
            str_starts_with($s, 'DROP SEQUENCE ') => [-2289],
            str_starts_with($s, 'ALTER TABLE ') => self::codigosAlterTable($s),
            default => [],
        };
    }

    /** @return list<int> */
    private static function codigosAlterTable(string $s): array
    {
        return match (true) {
            // ORA-02443: no se puede borrar una restricción que no existe.
            1 === preg_match('/ DROP CONSTRAINT /', $s) => [-2443],
            // ORA-00904: la columna ya no existe.
            1 === preg_match('/ DROP (COLUMN |\()/', $s) => [-904],
            // ORA-02260/02261: ya hay clave primaria / única igual; ORA-02264: nombre de restricción en uso;
            // ORA-02275: esa clave foránea ya existe.
            1 === preg_match('/ ADD CONSTRAINT /', $s) => [-2260, -2261, -2264, -2275],
            // ORA-01430: la columna ya existe.
            1 === preg_match('/ ADD ?\(/', $s), 1 === preg_match('/ ADD "/', $s) => [-1430],
            // ORA-01442: ya era NOT NULL; ORA-01451: ya admitía NULL.
            1 === preg_match('/ MODIFY /', $s) => [-1442, -1451],
            default => [],
        };
    }
}
