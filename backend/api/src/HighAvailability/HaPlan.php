<?php

declare(strict_types=1);

namespace App\HighAvailability;

use App\Dominio\Ident;

/**
 * What the system administrator asked for: how many copies of the API (and of the frontend) run on
 * this server. One copy means no redundancy; two to four keep the system answering if one fails.
 * The ha_agente container applies it (deploy/ha/agente.sh), which accepts exactly this shape.
 */
final readonly class HaPlan
{
    public const int MIN_COPIES = 1;
    public const int MAX_COPIES = 4;

    private function __construct(public int $copies, public string $requestId)
    {
    }

    public static function request(int $copies): self
    {
        if ($copies < self::MIN_COPIES || $copies > self::MAX_COPIES) {
            throw new \InvalidArgumentException("Copies out of range: {$copies}");
        }

        $hex = Ident::nuevo();

        return new self($copies, substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20));
    }

    /** The line the agent reads: `copias=<n> pedido=<uuid>`. */
    public function toAgentLine(): string
    {
        return "copias={$this->copies} pedido={$this->requestId}";
    }

    public static function fromAgentLine(string $line): ?self
    {
        if (1 !== preg_match('/^copias=([1-4]) pedido=([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$/', trim($line), $m)) {
            return null;
        }

        return new self((int) $m[1], $m[2]);
    }
}
