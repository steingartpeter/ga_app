<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

/**
 * A leltárra váró javítások téves darabjai tételenként és készletállapotonként. A visszajelzés és a felületi lista is
 * ezt vonja le a könyvelt mennyiségekből, hogy ugyanazt mutassák.
 */
final readonly class CountPendingParts
{
    public function __construct(private ReceiptRepository $receipts)
    {
    }

    /** @return array<int, array<string, int>> tétel → készletállapot → darab */
    public function ofNotice(int $noticeId): array
    {
        $wrong = [];
        foreach ($this->receipts->countRequested($noticeId) as $receipt) {
            $parts = ReceiptAllocation::takeFromEnd(
                $this->receipts->parts($receipt['id']),
                (int) $receipt['difference'],
            );
            foreach ($parts as $lineId => $quantity) {
                $status = $receipt['stock_status'];
                $wrong[$lineId][$status] = ($wrong[$lineId][$status] ?? 0) + $quantity;
            }
        }

        return $wrong;
    }
}
