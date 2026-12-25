<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

use App\Core\Repository;
use App\Domain\Stock\Gateway\InboundGateway;
use App\Interface\Parser\ColliLine;
use App\Interface\Parser\ColliPackage;
use PDO;

/** Szállítmány, avizó, számla, kolli és tétel; a készletmodul ezen át kérdezi a nyitott avizókat. */
final class NoticeRepository extends Repository implements InboundGateway
{
    /**
     * Zárolás nélkül olvas: a hívó a cikk sorát már zárolta, és nyitott avizó csak annak zárja alatt jöhet létre.
     * Egy közben lezáruló avizó legfeljebb ismételhető elutasítást okoz.
     */
    public function hasOpenNotice(int $ownerId, int $itemId): bool
    {
        return $this->openNoticeNumbers($ownerId, $itemId) !== [];
    }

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

    public function addNotice(int $shipmentId, string $shipmentNumber, int $ownerId): int
    {
        return $this->insert(
            'INSERT INTO inbound_notices (shipment_id, shipment_number, owner_id)
             VALUES (:shipment_id, :shipment_number, :owner_id)',
            ['shipment_id' => $shipmentId, 'shipment_number' => $shipmentNumber, 'owner_id' => $ownerId],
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
}
