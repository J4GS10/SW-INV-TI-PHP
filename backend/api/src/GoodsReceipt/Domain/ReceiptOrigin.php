<?php

declare(strict_types=1);

namespace App\GoodsReceipt\Domain;

/**
 * Where a receipt comes from (purchase, petty cash, donation, warranty…) and what each origin demands. The list
 * is a catalog Purchasing and IT extend (INV_ORIGEN_INGRESO): the rules live in its rows, not in the code.
 */
final readonly class ReceiptOrigin
{
    public const string PURCHASE = 'COMPRA';

    public function __construct(
        public int $id,
        public string $code,
        public bool $requiresPurchaseOrder,
        public bool $requiresInvoice,
        public bool $requiresSupplier,
        public bool $hasBookValue,
        public bool $requiresReplacedAsset,
        public bool $requiresAttachment,
        public bool $requiresDonor,
        public ?int $condition,
    ) {
    }

    /** @param array<string, mixed> $row a row of INV_ORIGEN_INGRESO */
    public static function fromRow(array $row): self
    {
        $flag = static fn (string $column): bool => 1 === (int) ($row[$column] ?? 0);

        return new self((int) $row['OIN_Origen'], (string) $row['OIN_Codigo'], $flag('OIN_Exige_Orden'), $flag('OIN_Exige_Factura'),
            $flag('OIN_Exige_Proveedor'), $flag('OIN_Valor_Contable'), $flag('OIN_Exige_Reemplazo'), $flag('OIN_Exige_Adjunto'),
            $flag('OIN_Exige_Donante'), null === ($row['CAC_Condicion'] ?? null) ? null : (int) $row['CAC_Condicion']);
    }

    /** @return array<string, bool> what the form asks for, by the same names the API uses */
    public function requirements(): array
    {
        return ['purchase_order' => $this->requiresPurchaseOrder, 'invoice' => $this->requiresInvoice, 'supplier' => $this->requiresSupplier,
            'book_value' => $this->hasBookValue, 'replaced_asset' => $this->requiresReplacedAsset, 'attachment' => $this->requiresAttachment,
            'donor' => $this->requiresDonor];
    }
}
