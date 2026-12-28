<?php

declare(strict_types=1);

namespace App\Http;

/**
 * Az átvétel végpontjainak válaszai: tételes mezőlisták a docs/api.md szerint. Ami nincs felsorolva, nem jut ki; így a
 * tételérték, a pénznem és a lezárási megjegyzés sem, a kérő jogaitól függetlenül.
 */
final class ReceivingJson
{
    private const array SHIPMENT = [
        'id', 'shipment_number', 'source', 'carrier_name', 'vehicle_plate', 'departed_on', 'created_at',
    ];
    private const array NOTICE = [
        'id', 'owner_id', 'owner_code', 'owner_name', 'status', 'package_count', 'arrived_count', 'done_count',
    ];
    private const array PACKAGE = [
        'id', 'notice_id', 'owner_id', 'owner_name', 'package_number', 'package_type', 'origin', 'status', 'zone', 'arrived_at',
        'done_at', 'done_by', 'line_count', 'received_line_count', 'has_receipts', 'has_open_no_fit',
    ];
    private const array PACKAGE_SHIPMENT = ['shipment_id', 'shipment_number', 'notice_status'];
    private const array ITEM = [
        'item_id', 'item_number', 'item_name', 'item_status', 'origin', 'line_count', 'expected_quantity',
        'received_quantity', 'damaged_quantity', 'on_hold_quantity',
    ];
    private const array PACKAGE_ITEM = ['on_hold', 'standard_location', 'no_fit_report', 'obstacle'];
    private const array RECEIPT = [
        'id', 'item_id', 'item_number', 'quantity', 'status', 'stock_status', 'location', 'received_by', 'received_at',
        'corrected_at', 'correction_reason', 'reported_quantity', 'replacement_receipt_id',
    ];
    private const array LINE = [
        'id', 'notice_id', 'package_id', 'package_number', 'item_number', 'item_name', 'origin', 'expected_quantity',
        'received_quantity', 'damaged_quantity', 'on_hold_quantity',
    ];
    private const array UNKNOWN_GOODS = ['id', 'notice_id', 'package_id', 'description', 'quantity', 'reported_at'];

    /** @param array<string, mixed> $page @return array<string, mixed> */
    public static function shipmentPage(array $page): array
    {
        return ['shipments' => array_map(self::shipment(...), $page['shipments'])] + $page;
    }

    /** @param array<string, mixed> $shipment @return array<string, mixed> kollik nélkül */
    public static function shipment(array $shipment): array
    {
        return self::pick(self::SHIPMENT, $shipment) + ['notices' => self::each(self::NOTICE, $shipment['notices'])];
    }

    /** @param array<string, mixed> $shipment @return array<string, mixed> */
    public static function shipmentWithPackages(array $shipment): array
    {
        return self::shipment($shipment) + ['packages' => self::each(self::PACKAGE, $shipment['packages'])];
    }

    /** @param array<string, mixed> $differences @return array<string, mixed> */
    public static function differences(array $differences): array
    {
        return [
            'missing_packages' => self::each(self::PACKAGE, $differences['missing_packages']),
            'packages_not_done' => self::each(self::PACKAGE, $differences['packages_not_done']),
            'packages_without_stock' => self::each(self::PACKAGE, $differences['packages_without_stock']),
            'lines' => self::each(self::LINE, $differences['lines']),
            'unknown_goods' => self::each(self::UNKNOWN_GOODS, $differences['unknown_goods']),
        ];
    }

    /** @param array<string, mixed> $package @return array<string, mixed> */
    public static function package(array $package): array
    {
        return self::pick([...self::PACKAGE, ...self::PACKAGE_SHIPMENT, 'invoice_number'], $package)
            + ['items' => self::each([...self::ITEM, ...self::PACKAGE_ITEM], $package['items'])];
    }

    /** @param array<string, mixed> $page @return array<string, mixed> */
    public static function packagePage(array $page): array
    {
        return ['packages' => self::each([...self::PACKAGE, ...self::PACKAGE_SHIPMENT], $page['packages'])] + $page;
    }

    /** @param array<string, mixed> $item @return array<string, mixed> */
    public static function item(array $item): array
    {
        return self::pick([...self::ITEM, 'on_hold', 'can_report_no_fit', 'targets'], $item);
    }

    /** @param list<array<string, mixed>> $receipts @return array<string, mixed> */
    public static function receipts(array $receipts): array
    {
        return ['receipts' => self::each(self::RECEIPT, $receipts)];
    }

    /** @param list<string> $fields @param list<array<string, mixed>> $rows @return list<array<string, mixed>> */
    private static function each(array $fields, array $rows): array
    {
        return array_map(static fn (array $row): array => self::pick($fields, $row), $rows);
    }

    /** @param list<string> $fields @param array<string, mixed> $row @return array<string, mixed> */
    private static function pick(array $fields, array $row): array
    {
        $picked = [];
        foreach ($fields as $field) {
            $picked[$field] = $row[$field];
        }

        return $picked;
    }
}
