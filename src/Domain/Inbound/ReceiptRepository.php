<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

use App\Core\Repository;
use App\Domain\Stock\Gateway\PackageReceipt;
use App\Domain\Stock\StockStatus;
use PDO;

/** Átvételek, elosztásuk és a tételek mennyiségei. Az elosztás csak bővíthető, ezért soha nem zárolva olvasott. */
final class ReceiptRepository extends Repository
{
    /** Az egyezéstől eltérő tétel (l) és kolli (p); a lezárás és az eltérések listája ugyanezt a feltételt használja. */
    public const string LINE_DIFFERS = "(l.origin = 'UNADVISED' OR l.received_quantity <> l.expected_quantity
        OR l.damaged_quantity > 0 OR l.on_hold_quantity > 0 OR l.count_pending_quantity > 0)";
    /** Készletre vett, vissza nem könyvelt darab a kolliban (p); ilyenkor az átvétele nem vonható vissza. */
    public const string PACKAGE_HAS_STOCK = 'EXISTS (
        SELECT 1 FROM inbound_lines b WHERE b.package_id = p.id AND b.received_quantity > 0
    )';
    public const string PACKAGE_WITHOUT_STOCK = 'NOT ' . self::PACKAGE_HAS_STOCK;

    /** @return list<NoticeLine> a fájl sorrendjében */
    public function lockLines(int $packageId, int $itemId): array
    {
        return array_map(NoticeLine::fromRow(...), $this->execute(
            'SELECT id, origin, expected_quantity, received_quantity, count_pending_quantity
             FROM inbound_lines WHERE package_id = :package_id AND item_id = :item_id ORDER BY id FOR UPDATE',
            ['package_id' => $packageId, 'item_id' => $itemId],
        )->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @param int $quantity előjeles */
    public function changeLine(int $lineId, StockStatus $status, int $quantity): void
    {
        $this->execute(
            'UPDATE inbound_lines
             SET received_quantity = received_quantity + :received,
                 damaged_quantity = damaged_quantity + :damaged,
                 on_hold_quantity = on_hold_quantity + :on_hold
             WHERE id = :id',
            [
                'received' => $quantity,
                'damaged' => $status === StockStatus::Damaged ? $quantity : 0,
                'on_hold' => $status === StockStatus::OnHold ? $quantity : 0,
                'id' => $lineId,
            ],
        );
    }

    public function addCountPending(int $lineId, int $quantity): void
    {
        $this->execute(
            'UPDATE inbound_lines SET count_pending_quantity = count_pending_quantity + :quantity WHERE id = :id',
            ['quantity' => $quantity, 'id' => $lineId],
        );
    }

    public function add(int $packageId, int $itemId, int $operationId, int $quantity): int
    {
        return $this->insert(
            'INSERT INTO inbound_receipts (package_id, owner_id, item_id, stock_operation_id, quantity)
             SELECT id, owner_id, :item_id, :stock_operation_id, :quantity FROM inbound_packages WHERE id = :package_id',
            [
                'package_id' => $packageId,
                'item_id' => $itemId,
                'stock_operation_id' => $operationId,
                'quantity' => $quantity,
            ],
        );
    }

    public function addPart(int $receiptId, int $lineId, int $quantity): void
    {
        $this->execute(
            'INSERT INTO inbound_receipt_lines (receipt_id, line_id, package_id, owner_id, item_id, quantity)
             SELECT r.id, :line_id, r.package_id, r.owner_id, r.item_id, :quantity
             FROM inbound_receipts r WHERE r.id = :receipt_id',
            ['receipt_id' => $receiptId, 'line_id' => $lineId, 'quantity' => $quantity],
        );
    }

    /** @return array<int, int> tétel → darab, a tételek sorrendjében */
    public function parts(int $receiptId): array
    {
        return array_map(intval(...), $this->execute(
            'SELECT line_id, quantity FROM inbound_receipt_lines WHERE receipt_id = :receipt_id ORDER BY line_id',
            ['receipt_id' => $receiptId],
        )->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /** A hely és a készletállapot a könyvelt mozgásból olvasható. */
    public function find(int $id): ?PackageReceipt
    {
        $row = $this->row(
            'SELECT r.id, r.package_id, r.owner_id, r.item_id, r.stock_operation_id, r.quantity,
                    m.location_id, m.stock_status
             FROM inbound_receipts r
             JOIN stock_movements m ON m.operation_id = r.stock_operation_id AND m.direction = 1
             WHERE r.id = :id',
            ['id' => $id],
        );

        return $row === null ? null : new PackageReceipt(
            (int) $row['id'],
            (int) $row['package_id'],
            (int) $row['owner_id'],
            (int) $row['item_id'],
            (int) $row['stock_operation_id'],
            (int) $row['quantity'],
            (int) $row['location_id'],
            StockStatus::from($row['stock_status']),
        );
    }

    public function lockIsValid(int $id): bool
    {
        return $this->row(
            "SELECT id FROM inbound_receipts WHERE id = :id AND status = 'VALID' FOR UPDATE",
            ['id' => $id],
        ) !== null;
    }

    public function markReversed(
        int $id,
        int $userId,
        string $reason,
        int $reversalOperationId,
        ?int $replacementId,
    ): void {
        $this->execute(
            "UPDATE inbound_receipts
             SET status = 'REVERSED', reversal_operation_id = :reversal_operation_id,
                 replacement_receipt_id = :replacement_receipt_id, corrected_by = :corrected_by,
                 corrected_at = UTC_TIMESTAMP(3), correction_reason = :correction_reason
             WHERE id = :id",
            [
                'reversal_operation_id' => $reversalOperationId,
                'replacement_receipt_id' => $replacementId,
                'corrected_by' => $userId,
                'correction_reason' => $reason,
                'id' => $id,
            ],
        );
    }

    public function markCountRequested(int $id, int $userId, string $reason, int $reportedQuantity): void
    {
        $this->execute(
            "UPDATE inbound_receipts
             SET status = 'COUNT_REQUESTED', reported_quantity = :reported_quantity, corrected_by = :corrected_by,
                 corrected_at = UTC_TIMESTAMP(3), correction_reason = :correction_reason
             WHERE id = :id",
            [
                'reported_quantity' => $reportedQuantity,
                'corrected_by' => $userId,
                'correction_reason' => $reason,
                'id' => $id,
            ],
        );
    }

    public function packageHasStock(int $packageId): bool
    {
        return $this->row(
            'SELECT p.id FROM inbound_packages p WHERE p.id = :package_id AND ' . self::PACKAGE_HAS_STOCK,
            ['package_id' => $packageId],
        ) !== null;
    }

    public function noticeHasStock(int $noticeId): bool
    {
        return $this->row(
            'SELECT l.id FROM inbound_lines l JOIN inbound_packages p ON p.id = l.package_id
             WHERE p.notice_id = :notice_id AND l.received_quantity > 0 LIMIT 1',
            ['notice_id' => $noticeId],
        ) !== null;
    }

    /**
     * Egyezés (spec-02, 3.5): minden tétel avizált, hiánytalanul, éppen és többlet nélkül érkezett, egyetlen javítás
     * sem vár leltárra, és minden kolliból vettek készletre árut. Könyvelés nélkül maradt, illetve nullára javított
     * nem avizált tételnél és üres kollinál az áru sorsa tisztázatlan, ezért ezekről a jogosult dönt.
     */
    public function noticeMatches(int $noticeId): bool
    {
        return $this->row(
            'SELECT p.id FROM inbound_packages p
             WHERE p.notice_id = :notice_id
               AND (' . self::PACKAGE_WITHOUT_STOCK . '
                    OR EXISTS (SELECT 1 FROM inbound_lines l WHERE l.package_id = p.id AND ' . self::LINE_DIFFERS . '))
             LIMIT 1',
            ['notice_id' => $noticeId],
        ) === null;
    }

    /**
     * A visszajelzés sorai a leltárra váró javítások nélkül. A nem avizált kolli számlaszáma üres lehet; az eredeti
     * avizóra hivatkozó kézi avizónál az eredeti egyetlen számlája áll itt.
     *
     * @return list<array<string, mixed>>
     */
    public function feedbackRows(int $noticeId): array
    {
        return $this->execute(
            'SELECT l.id, COALESCE(v.invoice_number, (
                        SELECT MIN(o.invoice_number) FROM inbound_invoices o
                        WHERE o.notice_id = n.original_notice_id HAVING COUNT(*) = 1
                    )) AS invoice_number,
                    p.package_number, i.item_number, l.expected_quantity, l.received_quantity, l.damaged_quantity,
                    l.on_hold_quantity
             FROM inbound_lines l
             JOIN inbound_packages p ON p.id = l.package_id
             JOIN inbound_notices n ON n.id = p.notice_id
             JOIN items i ON i.id = l.item_id
             LEFT JOIN inbound_invoices v ON v.id = p.invoice_id
             WHERE p.notice_id = :notice_id
             ORDER BY p.id, l.id',
            ['notice_id' => $noticeId],
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array{id: int, difference: int, stock_status: string}> a leltárra váró átvételek téves mennyisége */
    public function countRequested(int $noticeId): array
    {
        return $this->execute(
            "SELECT r.id, r.quantity - r.reported_quantity AS difference, m.stock_status
             FROM inbound_receipts r
             JOIN inbound_packages p ON p.id = r.package_id
             JOIN stock_movements m ON m.operation_id = r.stock_operation_id
             WHERE p.notice_id = :notice_id AND r.status = 'COUNT_REQUESTED'
             ORDER BY r.id",
            ['notice_id' => $noticeId],
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /** A lezárás ideje másodpercre, a visszajelzéshez. */
    public function closedAt(int $noticeId): string
    {
        return $this->row(
            "SELECT DATE_FORMAT(closed_at, '%Y-%m-%dT%H:%i:%sZ') AS closed_at FROM inbound_notices WHERE id = :id",
            ['id' => $noticeId],
        )['closed_at'];
    }
}
