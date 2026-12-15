<?php

declare(strict_types=1);

namespace App\Accounting\Infrastructure;

use Doctrine\DBAL\Connection;

/** The price agreed each time an asset went from a site to another country (FIN_ASSET_TRANSFER, insert only). */
final readonly class AssetTransferStore
{
    public function __construct(private Connection $connection)
    {
    }

    public function siteOf(string $asset): ?int
    {
        $site = $this->connection->fetchOne('SELECT "SED_Sede" FROM "INV_ACTIVO" WHERE "ACT_Activo" = :a', ['a' => $asset]);

        return false === $site || null === $site ? null : (int) $site;
    }

    /** Whether that custody movement took the asset to another country with an agreed price. */
    public function forMovement(string $movement): bool
    {
        return false !== $this->connection->fetchOne('SELECT 1 FROM FIN_ASSET_TRANSFER WHERE FAT_MOV_MOVEMENT = :m', ['m' => $movement]);
    }

    /** @param array{basis: string, amount: string, currency: string, cost: ?string, book_value: ?string, value_currency: ?string} $price */
    public function add(string $asset, string $movement, int $from, int $to, string $agreedOn, array $price, string $user): void
    {
        $this->connection->executeStatement('INSERT INTO FIN_ASSET_TRANSFER (FAT_ACT_ASSET, FAT_MOV_MOVEMENT, FAT_SED_FROM, FAT_SED_TO, FAT_AGREED_ON, FAT_PRICE_BASIS, '
            .'FAT_AGREED_PRICE, FAT_CURRENCY, FAT_ACQUISITION_COST, FAT_BOOK_VALUE, FAT_VALUE_CURRENCY, FAT_USU_CREATED_BY) '
            ."VALUES (:asset, :movement, :origin, :destination, TO_DATE(:agreed, 'YYYY-MM-DD'), :basis, :amount, :currency, :cost, :book, :value_currency, :creator)",
            ['asset' => $asset, 'movement' => $movement, 'origin' => $from, 'destination' => $to, 'agreed' => $agreedOn, 'basis' => $price['basis'],
                'amount' => $price['amount'], 'currency' => $price['currency'], 'cost' => $price['cost'], 'book' => $price['book_value'],
                'value_currency' => $price['value_currency'], 'creator' => $user]);
    }

    /** @return list<array<string, mixed>> most recent first */
    public function of(string $asset): array
    {
        return $this->connection->fetchAllAssociative("SELECT TO_CHAR(f.FAT_AGREED_ON, 'YYYY-MM-DD') \"AGREED_ON\", f.FAT_PRICE_BASIS \"BASIS\", f.FAT_AGREED_PRICE \"PRICE\", "
            .'f.FAT_CURRENCY "CURRENCY", f.FAT_ACQUISITION_COST "COST", f.FAT_BOOK_VALUE "BOOK_VALUE", f.FAT_VALUE_CURRENCY "VALUE_CURRENCY", '
            .'o."SED_Nombre" "FROM_SITE", d."SED_Nombre" "TO_SITE", u."USU_Username" "AGREED_BY" FROM FIN_ASSET_TRANSFER f '
            .'JOIN "INV_SEDE" o ON o."SED_Sede" = f.FAT_SED_FROM JOIN "INV_SEDE" d ON d."SED_Sede" = f.FAT_SED_TO '
            .'JOIN "INV_USUARIO" u ON u."USU_Usuario" = f.FAT_USU_CREATED_BY WHERE f.FAT_ACT_ASSET = :a ORDER BY f.FAT_ASSET_TRANSFER DESC', ['a' => $asset]);
    }
}
