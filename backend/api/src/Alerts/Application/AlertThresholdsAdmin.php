<?php

declare(strict_types=1);

namespace App\Alerts\Application;

use App\Alerts\Domain\ThresholdKey;
use App\Alerts\Infrastructure\AlertStore;
use App\Db\Transaccion;
use App\Dominio\ErrorDominio;
use App\Dominio\Roles;
use App\Repositorio\GobiernoRepositorio;
use App\Seguridad\Alcance;

/**
 * Who sets which threshold (decided by the user, 2026-12-01):
 * - ADMIN_TI sets every threshold; the global ones (licences, end of support, age per type) need
 *   global scope, the per-site ones only the site in scope.
 * - TECNICO sets only the per-site ones (warranty, loan and ticket days) for the sites in scope.
 * Removing a value goes back to the one above (site → global → default). Every change is audited.
 */
final readonly class AlertThresholdsAdmin
{
    public function __construct(
        private AlertStore $store,
        private Alcance $alcance,
        private Transaccion $transaccion,
        private GobiernoRepositorio $gobierno,
    ) {
    }

    /** @return list<ThresholdKey> */
    public static function keysFor(string $role): array
    {
        return match ($role) {
            Roles::ADMIN_TI => ThresholdKey::cases(),
            Roles::TECNICO => array_values(array_filter(ThresholdKey::cases(), static fn (ThresholdKey $k): bool => $k->bySite())),
            default => [],
        };
    }

    /** @return array{keys: list<array<string, mixed>>, values: list<array<string, mixed>>, sites: list<int>|null, names: array<string, array<int, string>>} */
    public function list(string $role): array
    {
        $allSites = $this->store->siteNames();
        $visibleSites = $this->alcance->sedesVisibles();
        $names = ['sites' => null === $visibleSites ? $allSites : array_intersect_key($allSites, array_flip($visibleSites))];
        // Licences and asset types: only for who sets their thresholds (ADMIN_TI).
        if (Roles::ADMIN_TI === $role) {
            $names['licenses'] = $this->store->licenseNames();
            $names['asset_types'] = $this->store->assetTypeNames();
        }
        $keys = self::keysFor($role);
        $sites = $this->alcance->sedesVisibles();
        $visible = array_map(static fn (ThresholdKey $k): string => $k->value, $keys);
        $values = array_values(array_filter($this->store->thresholds($this->alcance->lectura('ALR_THRESHOLD', 't')),
            static fn (array $t): bool => \in_array($t['key'], $visible, true)));

        return [
            'keys' => array_map(static fn (ThresholdKey $k): array => ['key' => $k->value, 'default' => $k->defaultValue(), 'min' => $k->range()[0],
                'max' => $k->range()[1], 'by_site' => $k->bySite(), 'subject' => $k->subject(), 'subject_only' => $k->subjectOnly(),
                'global_editable' => Roles::ADMIN_TI === $role && null === $sites && !$k->subjectOnly()], $keys),
            'values' => $values,
            'sites' => $sites,
            'names' => $names,
        ];
    }

    /**
     * Sets (or with null removes) one threshold; returns the new list.
     *
     * @return array{keys: list<array<string, mixed>>, values: list<array<string, mixed>>, sites: list<int>|null, names: array<string, array<int, string>>}
     */
    public function save(string $role, string $user, string $keyName, ?int $site, ?int $subject, ?int $value, ?string $ip): array
    {
        $key = ThresholdKey::tryFrom($keyName);
        if (null === $key || !\in_array($key, self::keysFor($role), true)) {
            throw ErrorDominio::prohibido('NOT_ENOUGH_PERMISSIONS');
        }
        // Global values (no site, no subject) are ADMIN_TI's even when a technician has global scope:
        // checked before the scope, so the answer says why (the role, not the sites).
        if (null === $site && null === $subject && Roles::ADMIN_TI !== $role) {
            throw ErrorDominio::prohibido('NOT_ENOUGH_PERMISSIONS');
        }
        $this->checkTarget($key, $site, $subject);
        if (null !== $value && !$key->accepts($value)) {
            throw ErrorDominio::invalido('THRESHOLD_OUT_OF_RANGE');
        }
        $this->transaccion->ejecutar(function () use ($key, $site, $subject, $value, $user, $ip): void {
            $before = $this->store->threshold($key->value, $site, $subject);
            if (null === $value) {
                $this->store->deleteThreshold($key->value, $site, $subject);
            } else {
                $this->store->saveThreshold($key->value, $site, $subject, $value, $user);
            }
            $this->gobierno->registrarAuditoria('ALERT_THRESHOLD_CHANGED', 'ALR_THRESHOLD', ['clave' => $key->value, 'sede' => $site, 'sujeto' => $subject,
                'antes' => $before, 'despues' => $value], $user, $ip, null, $site);
        });

        return $this->list($role);
    }

    private function checkTarget(ThresholdKey $key, ?int $site, ?int $subject): void
    {
        if (null !== $site && null !== $subject) {
            throw ErrorDominio::invalido('THRESHOLD_TARGET_INVALID');
        }
        if (null !== $subject) {
            $exists = match ($key->subject()) {
                'license' => $this->store->licenseExists($subject),
                'asset_type' => $this->store->assetTypeExists($subject),
                default => throw ErrorDominio::invalido('THRESHOLD_TARGET_INVALID'),
            };
            if (!$exists) {
                throw ErrorDominio::noEncontrado('THRESHOLD_TARGET_NOT_FOUND');
            }
            // Licences and asset types are global: only global scope changes them.
            $this->alcance->exigirGlobal();

            return;
        }
        if ($key->subjectOnly()) {
            throw ErrorDominio::invalido('THRESHOLD_TARGET_INVALID');
        }
        if (null !== $site) {
            if (!$key->bySite()) {
                throw ErrorDominio::invalido('THRESHOLD_TARGET_INVALID');
            }
            $this->alcance->exigirPropio($site);

            return;
        }
        $this->alcance->exigirGlobal();
    }
}
