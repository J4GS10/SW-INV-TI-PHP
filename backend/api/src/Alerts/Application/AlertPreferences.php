<?php

declare(strict_types=1);

namespace App\Alerts\Application;

use App\Alerts\Domain\AlertKind;
use App\Alerts\Domain\Recipient;
use App\Alerts\Infrastructure\AlertStore;
use App\Db\Transaccion;
use App\Dominio\ErrorDominio;
use App\Repositorio\GobiernoRepositorio;

/**
 * Which alerts each person receives and by which channel (Perfil → Notificaciones). Only the kinds
 * their role can see are offered; without a choice of their own, the default of their role applies.
 * Every change is audited.
 */
final readonly class AlertPreferences
{
    public function __construct(private AlertStore $store, private Transaccion $transaccion, private GobiernoRepositorio $gobierno)
    {
    }

    /** @return list<array<string, mixed>> */
    public function list(string $user, string $role): array
    {
        $recipient = new Recipient($user, $role, null, null, $this->store->preferences($user));
        $own = $this->store->preferences($user);

        return array_map(static fn (AlertKind $k): array => [
            'kind' => $k->value,
            ...$recipient->wants($k),
            'custom' => isset($own[$k->value]),
            'role_default' => $k->isDefaultFor($role),
            'lead_default' => $k->defaultLead(),
            'lead_max' => $k->maxLead(),
        ], AlertKind::forRole($role));
    }

    /**
     * @param list<array{kind: string, enabled: bool, email: bool, in_app: bool, lead: ?int, reset: bool}> $items
     *
     * @return list<array<string, mixed>>
     */
    public function save(string $user, string $role, array $items, ?string $ip): array
    {
        $this->transaccion->ejecutar(function () use ($user, $role, $items, $ip): void {
            $before = $this->store->preferences($user);
            foreach ($items as $i) {
                $kind = AlertKind::tryFrom($i['kind']);
                // A kind the role cannot see is not offered: asking for it is an error, not a silent no.
                if (null === $kind || !$kind->allows($role)) {
                    throw ErrorDominio::invalido('ALERT_KIND_NOT_ALLOWED');
                }
                if ($i['reset']) {
                    $this->store->deletePreference($user, $kind->value);
                    continue;
                }
                $lead = $i['lead'];
                if (null !== $lead && (null === $kind->maxLead() || $lead < 1 || $lead > $kind->maxLead())) {
                    throw ErrorDominio::invalido('ALERT_LEAD_OUT_OF_RANGE');
                }
                $this->store->savePreference($user, $kind->value, $i['enabled'], $i['email'], $i['in_app'], $lead);
            }
            $this->gobierno->registrarAuditoria('ALERT_PREFERENCES_CHANGED', 'ALR_PREFERENCE', [
                'antes' => $before, 'despues' => $this->store->preferences($user),
            ], $user, $ip);
        });

        return $this->list($user, $role);
    }
}
