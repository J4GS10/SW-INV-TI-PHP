<?php

declare(strict_types=1);

namespace App\Accounting\Application;

use App\Accounting\Domain\Money;
use App\Accounting\Infrastructure\AssetTransferStore;
use App\Dominio\ErrorDominio;

/**
 * The price two sites agree when an asset goes to another country: its book value of that day, its purchase cost, any other
 * amount, or nothing at all when the site that gives it writes it off as a gift. It stays in the history of the asset; what the asset cost, and its depreciation, do not change.
 *
 * @phpstan-type Agreement array{basis: string, amount: ?string, currency: ?string}
 * @phpstan-type Price array{basis: string, amount: string, currency: string, cost: ?string, book_value: ?string, value_currency: ?string}
 */
final readonly class AssetTransfers
{
    public const string BOOK_VALUE = 'BOOK_VALUE';
    public const string COST = 'COST';
    public const string OTHER = 'OTHER';
    /** Given away: the receiving site pays nothing and the giving one writes it off. */
    public const string NO_CHARGE = 'NO_CHARGE';
    public const array BASES = [self::BOOK_VALUE, self::COST, self::OTHER, self::NO_CHARGE];

    public function __construct(private AssetValuation $valuation, private AssetTransferStore $store)
    {
    }

    /** Whether that custody movement (hex) took the asset to another country: undoing it would need another agreed price. */
    public function crossedCountry(string $movement): bool
    {
        return $this->store->forMovement($movement);
    }

    /** The site that owns the asset. */
    public function siteOf(string $asset): ?int
    {
        return $this->store->siteOf($asset);
    }

    /**
     * The amount agreed. The book value and the cost are worked out here, components included, never taken from the request.
     *
     * @param Agreement $agreement
     *
     * @return Price
     */
    public function price(string $asset, array $agreement, \DateTimeImmutable $on): array
    {
        $totals = $this->valuation->forAsset($asset, $on)['totals'];
        // Without a cost, or with parts in two currencies, there is no single figure to start from.
        $value = 1 === \count($totals) ? $totals[0] : null;
        $worth = ['cost' => $value['acquisition_cost'] ?? null, 'book_value' => $value['book_value'] ?? null, 'value_currency' => $value['currency'] ?? null];
        if (self::OTHER === $agreement['basis']) {
            if (null === $agreement['amount'] || null === $agreement['currency']) {
                throw ErrorDominio::noProcesable('TRANSFER_PRICE_AMOUNT_REQUIRED');
            }

            return ['basis' => self::OTHER, 'amount' => Money::of($agreement['amount']), 'currency' => $agreement['currency'], ...$worth];
        }
        if (self::NO_CHARGE === $agreement['basis']) {
            // Zero, in the currency of the books; an asset without a cost needs the currency it is written off in.
            $currency = $worth['value_currency'] ?? $agreement['currency'] ?? throw ErrorDominio::noProcesable('TRANSFER_PRICE_AMOUNT_REQUIRED');

            return ['basis' => self::NO_CHARGE, 'amount' => Money::of('0'), 'currency' => $currency, ...$worth];
        }
        if (null === $value) {
            throw ErrorDominio::noProcesable('TRANSFER_PRICE_AMOUNT_REQUIRED');
        }

        return ['basis' => $agreement['basis'], 'amount' => (string) (self::COST === $agreement['basis'] ? $worth['cost'] : $worth['book_value']),
            'currency' => (string) $value['currency'], ...$worth];
    }

    /** @param Price $price */
    public function record(string $asset, string $movement, int $from, int $to, string $agreedOn, array $price, string $user): void
    {
        $this->store->add($asset, $movement, $from, $to, $agreedOn, $price, $user);
    }

    /** @return list<array<string, mixed>> every time it went to another country, most recent first */
    public function history(string $asset): array
    {
        $money = static fn (mixed $v): ?string => null === $v ? null : Money::of($v);

        return array_map(static fn (array $r): array => ['agreed_on' => $r['AGREED_ON'], 'from_site' => $r['FROM_SITE'], 'to_site' => $r['TO_SITE'], 'basis' => $r['BASIS'],
            'price' => $money($r['PRICE']), 'currency' => $r['CURRENCY'], 'acquisition_cost' => $money($r['COST']), 'book_value' => $money($r['BOOK_VALUE']),
            'value_currency' => $r['VALUE_CURRENCY'], 'agreed_by' => $r['AGREED_BY']], $this->store->of($asset));
    }
}
