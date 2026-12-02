<?php

declare(strict_types=1);

namespace App\Alerts\Application;

use App\Alerts\Domain\AlertKind;
use App\Alerts\Infrastructure\AlertStore;

/**
 * The bell: a person's own alerts, newest first. Each one carries its kind and parameters so the
 * screen writes it in the person's language, and whether it is still open.
 */
final readonly class AlertInbox
{
    private const int LIMIT = 50;

    public function __construct(private AlertStore $store)
    {
    }

    /** @return array{unread: int, items: list<array<string, mixed>>} */
    public function of(string $user): array
    {
        return [
            'unread' => $this->store->unreadCount($user),
            'items' => array_map(static function (array $n): array {
                $params = null === $n['detail'] ? [] : json_decode($n['detail'], true);

                return ['id' => $n['id'], 'kind' => $n['kind'], 'title' => $n['title'], 'params' => \is_array($params) ? $params : [],
                    'link' => AlertKind::tryFrom($n['kind'])?->link(), 'created_at' => $n['created_at'], 'read' => $n['read'], 'open' => $n['open']];
            }, $this->store->notificationsOf($user, self::LIMIT)),
        ];
    }

    /** @return array{unread: int, items: list<array<string, mixed>>} */
    public function markRead(string $user, ?int $id): array
    {
        $this->store->markRead($user, $id);

        return $this->of($user);
    }
}
