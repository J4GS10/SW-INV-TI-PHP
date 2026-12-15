<?php

declare(strict_types=1);

namespace App\DataQuality\Domain;

use App\Dominio\Roles;

/** Records to complete or that do not add up. Each role sees only what it can put right. */
enum QualityCheck: string
{
    case CustodyInactivePerson = 'custody_inactive_person';
    case StatusMismatch = 'status_mismatch';
    case AssetsWithoutSerial = 'assets_without_serial';
    case MissingSpecifications = 'missing_specifications';
    case IpOutOfRange = 'ip_out_of_range';
    case ExtensionsWithoutDevice = 'extensions_without_device';
    case PeopleUnclassified = 'people_unclassified';
    case ProvisionalEmails = 'provisional_emails';
    case AssetsWithoutCost = 'assets_without_cost';
    case ModelsWithoutType = 'models_without_type';

    public function allows(string $role): bool
    {
        return match ($this) {
            self::AssetsWithoutSerial, self::MissingSpecifications, self::IpOutOfRange, self::ExtensionsWithoutDevice => \in_array($role, Roles::OPERATIVO, true),
            default => Roles::ADMIN_TI === $role,
        };
    }

    /** @return 'high'|'medium'|'low' low ones are listed, but do not count as pending */
    public function severity(): string
    {
        return match ($this) {
            self::CustodyInactivePerson, self::StatusMismatch => 'high',
            self::AssetsWithoutCost, self::ModelsWithoutType => 'low',
            default => 'medium',
        };
    }

    /** Whether each record belongs to a site. Models are of the whole company. */
    public function hasSite(): bool
    {
        return self::ModelsWithoutType !== $this;
    }
}
