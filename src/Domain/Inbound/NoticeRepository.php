<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

use App\Core\Repository;
use App\Interface\Parser\ColliLine;
use App\Interface\Parser\ColliPackage;
use PDO;

/** Szállítmány, avizó, számla, kolli és tétel; az átvett mennyiségeket a ReceiptRepository vezeti. */
final class NoticeRepository extends Repository
{
    private const string SELECT_NOTICE = 'SELECT id, shipment_id, shipment_number, owner_id, status FROM inbound_notices';
    private const string SELECT_PACKAGE = 'SELECT id, notice_id, owner_id, package_number, status, arrived_by, arrived_at
        FROM inbound_packages';

    /**
     * Zárolás nélkül olvas: a hívó a cikk sorát már zárolta, és nyitott avizó csak annak zárja alatt jöhet létre.
     * Egy közben lezáruló avizó legfeljebb ismételhető elutasítást okoz.
     */
    public function hasOpenNotice(int $ownerId, int $itemId): bool
    {
        return $this->openNoticeNumbers($ownerId, $itemId) !== [];
    }

    /** @return list<string> legfeljebb öt szállítmányazonosító */
    public function openNoticeNumbers(int $ownerId, int $itemId): array
    {
        return $this->execute(
            "SELECT DISTINCT n.shipment_number FROM inbound_lines l
             JOIN inbound_packages p ON p.id = l.package_id
             JOIN inbound_notices n ON n.id = p.notice_id
             WHERE l.owner_id = :owner_id AND l.item_id = :item_id
               AND n.status IN ('ANNOUNCED', 'RECEIVING', 'DISCREPANCY')
             ORDER BY n.shipment_number LIMIT 5",
            ['owner_id' => $ownerId, 'item_id' => $itemId],
        )->fetchAll(PDO::FETCH_COLUMN);
    }

    /** Visszavont avizóé is: a szállítmányazonosító tulajdonosonként egyszer használható. */
    public function shipmentExists(int $ownerId, string $shipmentNumber): bool
    {
        return $this->row(
            'SELECT id FROM inbound_notices WHERE owner_id = :owner_id AND shipment_number = :shipment_number',
            ['owner_id' => $ownerId, 'shipment_number' => $shipmentNumber],
        ) !== null;
    }

    public function invoiceExists(int $ownerId, string $invoiceNumber): bool
    {
        return $this->row(
            'SELECT id FROM inbound_invoices WHERE owner_id = :owner_id AND invoice_number = :invoice_number',
            ['owner_id' => $ownerId, 'invoice_number' => $invoiceNumber],
        ) !== null;
    }

    public function addShipment(int $fileId, ColliPackage $package): int
    {
        return $this->insert(
            "INSERT INTO inbound_shipments
                 (source, inbound_file_id, shipment_number, carrier_name, vehicle_plate, departed_on)
             VALUES ('FILE', :inbound_file_id, :shipment_number, :carrier_name, :vehicle_plate, :departed_on)",
            [
                'inbound_file_id' => $fileId,
                'shipment_number' => $package->shipmentNumber,
                'carrier_name' => $package->carrierName,
                'vehicle_plate' => $package->vehiclePlate,
                'departed_on' => $package->departedOn,
            ],
        );
    }

    public function addNotice(int $shipmentId, string $shipmentNumber, int $ownerId, ?int $originalNoticeId = null): int
    {
        return $this->insert(
            'INSERT INTO inbound_notices (shipment_id, shipment_number, owner_id, original_notice_id)
             VALUES (:shipment_id, :shipment_number, :owner_id, :original_notice_id)',
            [
                'shipment_id' => $shipmentId,
                'shipment_number' => $shipmentNumber,
                'owner_id' => $ownerId,
                'original_notice_id' => $originalNoticeId,
            ],
        );
    }

    public function addInvoice(int $noticeId, int $ownerId, string $invoiceNumber): int
    {
        return $this->insert(
            'INSERT INTO inbound_invoices (notice_id, owner_id, invoice_number)
             VALUES (:notice_id, :owner_id, :invoice_number)',
            ['notice_id' => $noticeId, 'owner_id' => $ownerId, 'invoice_number' => $invoiceNumber],
        );
    }

    public function addPackage(int $noticeId, int $ownerId, int $invoiceId, ColliPackage $package): int
    {
        return $this->insert(
            "INSERT INTO inbound_packages
                 (notice_id, owner_id, invoice_id, package_number, package_type, sequence_number, origin)
             VALUES (:notice_id, :owner_id, :invoice_id, :package_number, :package_type, :sequence_number, 'ADVISED')",
            [
                'notice_id' => $noticeId,
                'owner_id' => $ownerId,
                'invoice_id' => $invoiceId,
                'package_number' => $package->packageNumber,
                'package_type' => $package->packageType,
                'sequence_number' => $package->sequenceNumber,
            ],
        );
    }

    /** A tételek a fájl sorrendjében jönnek létre: az átvett darabok az id sorrendjében oszlanak majd szét. */
    public function addLine(int $packageId, int $ownerId, int $itemId, ColliLine $line): void
    {
        $this->execute(
            "INSERT INTO inbound_lines
                 (package_id, owner_id, item_id, origin, purchase_order_number, purchase_order_line,
                  expected_quantity, value_amount, value_currency)
             VALUES (:package_id, :owner_id, :item_id, 'ADVISED', :purchase_order_number, :purchase_order_line,
                  :expected_quantity, :value_amount, :value_currency)",
            [
                'package_id' => $packageId,
                'owner_id' => $ownerId,
                'item_id' => $itemId,
                'purchase_order_number' => $line->purchaseOrderNumber,
                'purchase_order_line' => $line->purchaseOrderLine,
                'expected_quantity' => $line->quantity,
                'value_amount' => $line->valueAmount,
                'value_currency' => $line->valueCurrency,
            ],
        );
    }

    // ---------------------------------------------------------------- Kézi felvétel

    public function addManualShipment(string $shipmentNumber, int $userId): int
    {
        return $this->insert(
            "INSERT INTO inbound_shipments (source, shipment_number, created_by)
             VALUES ('MANUAL', :shipment_number, :created_by)",
            ['shipment_number' => $shipmentNumber, 'created_by' => $userId],
        );
    }

    public function addUnadvisedPackage(Notice $notice, ?int $invoiceId, string $number, ?string $type): int
    {
        return $this->insert(
            "INSERT INTO inbound_packages (notice_id, owner_id, invoice_id, package_number, package_type, origin)
             VALUES (:notice_id, :owner_id, :invoice_id, :package_number, :package_type, 'UNADVISED')",
            [
                'notice_id' => $notice->id,
                'owner_id' => $notice->ownerId,
                'invoice_id' => $invoiceId,
                'package_number' => $number,
                'package_type' => $type,
            ],
        );
    }

    public function addUnadvisedLine(int $packageId, int $ownerId, int $itemId): int
    {
        return $this->insert(
            "INSERT INTO inbound_lines (package_id, owner_id, item_id, origin, expected_quantity)
             VALUES (:package_id, :owner_id, :item_id, 'UNADVISED', 0)",
            ['package_id' => $packageId, 'owner_id' => $ownerId, 'item_id' => $itemId],
        );
    }

    public function invoiceIdOnNotice(int $noticeId, string $invoiceNumber): ?int
    {
        return $this->ids(
            'SELECT id FROM inbound_invoices WHERE notice_id = :notice_id AND invoice_number = :invoice_number',
            ['notice_id' => $noticeId, 'invoice_number' => $invoiceNumber],
        )[0] ?? null;
    }

    public function itemOnPackage(int $packageId, int $itemId): bool
    {
        return $this->ids(
            'SELECT id FROM inbound_lines WHERE package_id = :package_id AND item_id = :item_id LIMIT 1',
            ['package_id' => $packageId, 'item_id' => $itemId],
        ) !== [];
    }

    // ---------------------------------------------------------------- Avizó

    public function find(int $id): ?Notice
    {
        return self::notice($this->row(self::SELECT_NOTICE . ' WHERE id = :id', ['id' => $id]));
    }

    public function lock(int $id): ?Notice
    {
        return self::notice($this->row(self::SELECT_NOTICE . ' WHERE id = :id FOR UPDATE', ['id' => $id]));
    }

    /** A szállítmány avizóinak köre a létrehozása után nem változik. @return list<Notice> növekvő azonosítóval */
    public function ofShipment(int $shipmentId): array
    {
        return array_map(Notice::fromRow(...), $this->execute(
            self::SELECT_NOTICE . ' WHERE shipment_id = :shipment_id ORDER BY id',
            ['shipment_id' => $shipmentId],
        )->fetchAll(PDO::FETCH_ASSOC));
    }

    public function isManual(int $shipmentId): bool
    {
        return $this->row(
            "SELECT id FROM inbound_shipments WHERE id = :id AND source = 'MANUAL'",
            ['id' => $shipmentId],
        ) !== null;
    }

    /** @param int|null $closedBy csak lezáráskor és visszavonáskor */
    public function changeStatus(int $id, NoticeStatus $status, ?int $closedBy, ?string $note): void
    {
        $this->execute(
            'UPDATE inbound_notices
             SET status = :status, closed_by = :closed_by, closing_note = :closing_note,
                 closed_at = ' . ($closedBy === null ? 'NULL' : 'UTC_TIMESTAMP(3)') . '
             WHERE id = :id',
            ['status' => $status->value, 'closed_by' => $closedBy, 'closing_note' => $note, 'id' => $id],
        );
    }

    // ---------------------------------------------------------------- Kolli

    public function findPackage(int $id): ?Package
    {
        return self::package($this->row(self::SELECT_PACKAGE . ' WHERE id = :id', ['id' => $id]));
    }

    public function lockPackage(int $id): ?Package
    {
        return self::package($this->row(self::SELECT_PACKAGE . ' WHERE id = :id FOR UPDATE', ['id' => $id]));
    }

    public function packageIdInShipment(int $shipmentId, string $packageNumber): ?int
    {
        return $this->ids(
            'SELECT p.id FROM inbound_packages p JOIN inbound_notices n ON n.id = p.notice_id
             WHERE n.shipment_id = :shipment_id AND p.package_number = :package_number',
            ['shipment_id' => $shipmentId, 'package_number' => $packageNumber],
        )[0] ?? null;
    }

    /** A szállítmány bármely tulajdonosának van-e átvett kollija. */
    public function hasArrivedPackage(int $shipmentId): bool
    {
        return $this->ids(
            "SELECT p.id FROM inbound_packages p JOIN inbound_notices n ON n.id = p.notice_id
             WHERE n.shipment_id = :shipment_id AND p.status = 'ARRIVED' LIMIT 1",
            ['shipment_id' => $shipmentId],
        ) !== [];
    }

    /** @param int|null $userId az átvevő; NULL: a kolli újra várt */
    public function setPackageArrival(int $id, ?int $userId): void
    {
        $this->execute(
            'UPDATE inbound_packages SET status = :status, arrived_by = :arrived_by, arrived_at = '
            . ($userId === null ? 'NULL' : 'UTC_TIMESTAMP(3)') . ' WHERE id = :id',
            [
                'status' => ($userId === null ? PackageStatus::Expected : PackageStatus::Arrived)->value,
                'arrived_by' => $userId,
                'id' => $id,
            ],
        );
    }

    /** @param array<string, mixed>|null $row */
    private static function notice(?array $row): ?Notice
    {
        return $row === null ? null : Notice::fromRow($row);
    }

    /** @param array<string, mixed>|null $row */
    private static function package(?array $row): ?Package
    {
        return $row === null ? null : Package::fromRow($row);
    }
}
