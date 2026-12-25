<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

use App\Interface\Export\CsvWriter;
use App\Interface\Outbox\OutboxRepository;

/**
 * A lezárt avizó visszajelzése a tulajdonosnak (spec-02, 3.9). A lezárás tranzakciójában fut, és csak outbox sort ír:
 * a tartalom és a fájlnév ettől kezdve változatlan, akárhányszor kell is küldeni.
 */
final readonly class ReceiptFeedback
{
    private const array HEADER = [
        'szamla', 'csomag', 'cikkszam', 'vart', 'atvett', 'serult', 'visszatartott', 'lezarva_utc',
    ];

    public function __construct(
        private ReceiptRepository $receipts,
        private CountPendingParts $countPending,
        private OutboxRepository $outbox,
    ) {
    }

    public function queue(Notice $notice): void
    {
        $closedAt = $this->receipts->closedAt($notice->id);
        $this->outbox->add(
            $notice->ownerId,
            'RECEIPT_FEEDBACK',
            $notice->id,
            sprintf('receipt-%010d-%s.csv', $notice->id, str_replace(['-', ':'], '', $closedAt)),
            $this->content($notice->id, $closedAt),
        );
    }

    private function content(int $noticeId, string $closedAt): string
    {
        $wrong = $this->countPending->ofNotice($noticeId);
        $rows = [self::HEADER];
        foreach ($this->receipts->feedbackRows($noticeId) as $row) {
            $pending = $wrong[$row['id']] ?? [];
            $rows[] = [
                $row['invoice_number'] ?? '',
                $row['package_number'],
                $row['item_number'],
                $row['expected_quantity'],
                $row['received_quantity'] - array_sum($pending),
                $row['damaged_quantity'] - ($pending['DAMAGED'] ?? 0),
                $row['on_hold_quantity'] - ($pending['ON_HOLD'] ?? 0),
                $closedAt,
            ];
        }

        return CsvWriter::write($rows);
    }
}
