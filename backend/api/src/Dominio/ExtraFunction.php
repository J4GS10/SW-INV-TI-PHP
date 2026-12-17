<?php

declare(strict_types=1);

namespace App\Dominio;

/**
 * Additional functions the system administrator may add to one account, on top of its role. The list is closed: each
 * one opens a few named routes (#[Autenticado(functions: …)]) and nothing else, always within the sites of the account.
 *
 * Who may receive each one is part of the definition. System administration and security never receive one, and none
 * of them gives access to accounts. What the role hides stays hidden: a role without costs does not see them here either.
 */
enum ExtraFunction: string
{
    /** Read equipment, stock, movements and maintenance. */
    case ViewInventory = 'VIEW_INVENTORY';
    /** Download the lists the role already sees on screen, without costs for the roles that do not see them. */
    case ExportReports = 'EXPORT_REPORTS';
    /** Register employees and correct their data. Not their leaving, their identity document or merging records. */
    case RegisterEmployees = 'REGISTER_EMPLOYEES';
    /** Register equipment one by one. */
    case RegisterAssets = 'REGISTER_ASSETS';
    /** Create and correct brands and models. */
    case ManageModels = 'MANAGE_MODELS';
    /** Create and correct buildings, levels and areas of its sites. */
    case ManageLocations = 'MANAGE_LOCATIONS';
    /** Create and correct consumables and the printers they fit. */
    case ManageConsumables = 'MANAGE_CONSUMABLES';
    /** Approve or reject what another person requested (never the own requests). */
    case ApproveRequests = 'APPROVE_REQUESTS';

    /** @return list<string> */
    public function roles(): array
    {
        return match ($this) {
            self::ViewInventory => [Roles::COMPRAS],
            self::ExportReports => [Roles::TECNICO, Roles::CONSULTA],
            self::RegisterEmployees => [Roles::TECNICO, Roles::CONSULTA, Roles::COMPRAS],
            self::RegisterAssets, self::ManageLocations, self::ManageConsumables => [Roles::TECNICO],
            self::ManageModels, self::ApproveRequests => [Roles::TECNICO, Roles::COMPRAS],
        };
    }

    public function fits(string $role): bool
    {
        return \in_array($role, $this->roles(), true);
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * The valid ones for a role, in the order of the list. What no longer fits (the role changed) does not count, even
     * if the database still kept it.
     *
     * @param list<string> $stored
     *
     * @return list<self>
     */
    public static function effective(array $stored, string $role): array
    {
        return array_values(array_filter(self::cases(), static fn (self $f): bool => \in_array($f->value, $stored, true) && $f->fits($role)));
    }
}
