<?php

declare(strict_types=1);

namespace App\Dominio;

/** What changed in a record, for the audit (`diff`, the table the audit screen shows): never secrets nor amounts. */
final class AuditDiff
{
    /** Amounts are not written to the audit (roles without access to values read it): only that they changed. */
    private const string MONEY = '/costo|precio|valor_contable|moneda|unit_cost/i';
    private const array NOT_MONEY = ['PAI_Moneda', 'DEP_Codigo_Costos'];
    private const string SECRET = '/clave|password|contrasena|secret|token|huella/i';

    /**
     * @param array<string, mixed> $current the record before the change
     * @param array<string, mixed> $changes what was asked to change
     *
     * @return array<string, array{antes: mixed, despues: mixed}> only the columns that really change
     */
    public static function between(array $current, array $changes, string ...$ignored): array
    {
        $diff = [];
        foreach ($changes as $column => $value) {
            if (!\array_key_exists($column, $current) || \in_array($column, $ignored, true) || self::same($current[$column], $value)) {
                continue;
            }
            // SYS_: la configuración global (p. ej. la longitud mínima de la contraseña) no guarda secretos.
            $hidden = (1 === preg_match(self::SECRET, $column) && !str_starts_with($column, 'SYS_')) || (1 === preg_match(self::MONEY, $column) && !\in_array($column, self::NOT_MONEY, true));
            $diff[$column] = $hidden ? ['antes' => '***', 'despues' => '***'] : ['antes' => $current[$column], 'despues' => $value];
        }

        return $diff;
    }

    /** Oracle returns numbers as text and booleans as 0 or 1: the same value is not a change. */
    private static function same(mixed $a, mixed $b): bool
    {
        if (\is_array($a) || \is_array($b) || \is_object($a) || \is_object($b)) {
            return $a === $b;
        }
        $text = static fn (mixed $v): string => \is_bool($v) ? ($v ? '1' : '0') : trim((string) (\is_scalar($v) ? $v : ''));

        return $text($a) === $text($b) || (is_numeric($a) && is_numeric($b) && (float) $a === (float) $b);
    }
}
