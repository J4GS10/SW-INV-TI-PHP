<?php

declare(strict_types=1);

namespace App\Alerts\Domain;

/**
 * What the system watches and warns about once it crosses its threshold. Each kind knows which
 * notification rule governs it (the administrator can switch the rule off for everyone), which
 * roles may ask for it (a role never gets an alert about data it cannot see) and which roles
 * receive it unless they change their own preferences.
 */
enum AlertKind: string
{
    case CONSUMABLE_LOW = 'consumable_low';
    case INK_LOW = 'ink_low';
    case LICENSE_SEATS = 'license_seats';
    case LICENSE_EXPIRING = 'license_expiring';
    case WARRANTY_EXPIRING = 'warranty_expiring';
    case LOAN_OVERDUE = 'loan_overdue';
    case TICKET_STALE = 'ticket_stale';
    case DEPRECIATION_ENDING = 'depreciation_ending';
    case MODEL_END_OF_SUPPORT = 'model_end_of_support';
    case ASSET_TOO_OLD = 'asset_too_old';

    private const string ADMIN_TI = 'ADMIN_TI';
    private const string TECNICO = 'TECNICO';
    private const string COMPRAS = 'COMPRAS';
    private const string AUDITOR = 'AUDITOR';
    private const string CONSULTA = 'CONSULTA';

    /** Template and rule (EventoNotificacion value) of its email. */
    public function event(): string
    {
        return match ($this) {
            self::CONSUMABLE_LOW => 'stock_bajo',
            self::INK_LOW => 'tinta_baja',
            self::LICENSE_SEATS => 'licencia_por_agotar',
            self::LICENSE_EXPIRING => 'licencia_por_vencer',
            self::WARRANTY_EXPIRING => 'garantia_por_vencer',
            self::LOAN_OVERDUE => 'prestamo_vencido',
            self::TICKET_STALE => 'ticket_antiguo',
            self::DEPRECIATION_ENDING => 'depreciacion_completa',
            self::MODEL_END_OF_SUPPORT => 'fin_de_soporte',
            self::ASSET_TOO_OLD => 'equipo_obsoleto',
        };
    }

    /** @return list<string> roles that may receive it: what the role can see */
    public function allowedRoles(): array
    {
        return match ($this) {
            self::CONSUMABLE_LOW, self::INK_LOW, self::WARRANTY_EXPIRING => [self::ADMIN_TI, self::TECNICO, self::COMPRAS, self::AUDITOR, self::CONSULTA],
            self::LICENSE_SEATS, self::LICENSE_EXPIRING, self::LOAN_OVERDUE, self::TICKET_STALE => [self::ADMIN_TI, self::TECNICO, self::AUDITOR],
            // Costs: the technician and read-only roles without costs never see them.
            self::DEPRECIATION_ENDING => [self::ADMIN_TI, self::COMPRAS, self::AUDITOR],
            self::MODEL_END_OF_SUPPORT, self::ASSET_TOO_OLD => [self::ADMIN_TI, self::TECNICO, self::AUDITOR, self::CONSULTA],
        };
    }

    /** @return list<string> roles that receive it until each person changes it */
    public function defaultRoles(): array
    {
        return match ($this) {
            self::CONSUMABLE_LOW, self::INK_LOW, self::WARRANTY_EXPIRING => [self::ADMIN_TI, self::TECNICO, self::COMPRAS],
            self::LICENSE_SEATS, self::LICENSE_EXPIRING, self::LOAN_OVERDUE, self::TICKET_STALE,
            self::MODEL_END_OF_SUPPORT, self::ASSET_TOO_OLD => [self::ADMIN_TI, self::TECNICO],
            self::DEPRECIATION_ENDING => [self::ADMIN_TI, self::COMPRAS],
        };
    }

    public function allows(string $role): bool
    {
        return \in_array($role, $this->allowedRoles(), true);
    }

    public function isDefaultFor(string $role): bool
    {
        return \in_array($role, $this->defaultRoles(), true);
    }

    /** Lead time the person may choose (months before the depreciation ends); null if the kind has none. */
    public function defaultLead(): ?int
    {
        return self::DEPRECIATION_ENDING === $this ? 3 : null;
    }

    /** Highest lead a person may ask for. */
    public function maxLead(): ?int
    {
        return self::DEPRECIATION_ENDING === $this ? 24 : null;
    }

    /** Screen that shows the thing, for the bell. */
    public function link(): string
    {
        return match ($this) {
            self::CONSUMABLE_LOW, self::INK_LOW => '/consumibles',
            self::LICENSE_SEATS, self::LICENSE_EXPIRING => '/software',
            self::WARRANTY_EXPIRING => '/compras/garantias',
            self::LOAN_OVERDUE => '/operaciones/movimientos',
            self::TICKET_STALE => '/mantenimiento',
            self::DEPRECIATION_ENDING => '/contabilidad/activos-fijos',
            self::MODEL_END_OF_SUPPORT, self::ASSET_TOO_OLD => '/activos',
        };
    }

    /** @return list<self> kinds a role may ask for */
    public static function forRole(string $role): array
    {
        return array_values(array_filter(self::cases(), static fn (self $k): bool => $k->allows($role)));
    }
}
