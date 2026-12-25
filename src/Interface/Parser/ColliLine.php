<?php

declare(strict_types=1);

namespace App\Interface\Parser;

/** Kollitétel („D” sor). A NULL mező hibás volt a fájlban; hibátlan fájlban csak a megnevezés lehet üres. */
final readonly class ColliLine
{
    public function __construct(
        public int $lineNumber,
        public ?string $customerNumber,
        public ?string $invoiceNumber,
        public ?string $itemNumber,
        public ?string $itemName,
        public ?int $quantity,
        /** Tizedesponttal és két tizedessel, szövegként: az összeg soha nem float. */
        public ?string $valueAmount,
        public ?string $valueCurrency,
        public ?string $purchaseOrderNumber,
        public ?string $purchaseOrderLine,
        public ?string $packageNumber,
        public ?int $sequenceNumber,
    ) {
    }
}
