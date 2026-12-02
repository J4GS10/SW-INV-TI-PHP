<?php

declare(strict_types=1);

namespace App\Alerts\Domain;

/**
 * Spanish one-line title of an alert, for the email subject line, the stored record and the logs.
 * The screens translate the alert themselves from its kind and parameters (es, en, it).
 */
final class AlertText
{
    /** @param array<string, scalar|null> $p */
    public static function title(AlertKind $kind, array $p): string
    {
        $s = static fn (string $k): string => (string) ($p[$k] ?? '');
        $site = '' === $s('site') ? '' : ' en '.$s('site');

        return match ($kind) {
            AlertKind::CONSUMABLE_LOW => "Stock bajo: {$s('name')} ({$s('stock')} de mínimo {$s('minimum')})",
            AlertKind::INK_LOW => "Tinta baja: {$s('consumable')} en {$s('asset')} ({$s('level')} %)",
            AlertKind::LICENSE_SEATS => "Licencia por agotar: {$s('name')} ({$s('used')} de {$s('total')})",
            AlertKind::LICENSE_EXPIRING => "Licencia por vencer: {$s('name')} el {$s('date')}",
            AlertKind::WARRANTY_EXPIRING => "Garantías por vencer{$site}: {$s('count')} en {$s('month')}",
            AlertKind::LOAN_OVERDUE => "Préstamo vencido: {$s('asset')} (debía volver el {$s('date')})",
            AlertKind::TICKET_STALE => "Ticket abierto hace {$s('days')} días: {$s('asset')}",
            AlertKind::DEPRECIATION_ENDING => "Depreciación completa{$site}: {$s('count')} activos en {$s('month')}",
            AlertKind::MODEL_END_OF_SUPPORT => "Fin de soporte de {$s('model')} el {$s('date')}{$site} ({$s('count')} equipos)",
            AlertKind::ASSET_TOO_OLD => "Equipos con más de {$s('years')} años{$site}: {$s('count')} {$s('type')}",
        };
    }
}
