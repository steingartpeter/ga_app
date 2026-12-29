<?php

declare(strict_types=1);

namespace App\Http;

/**
 * Az irodai beérkeztetés oldalainak adatai: az átvétel JSON-válaszai (ReceivingJson) az irodának szóló mezőkkel
 * kiegészítve, a docs/api.md szerint. A rejtett szöveg (megjegyzés, indok) kulcsa megmarad null értékkel, a tételérték
 * jog nélkül a kulcsával együtt hiányzik.
 */
final class OfficeInboundJson
{
    private const array NOTICE = ['original_notice_id', 'closed_at', 'closing_note'];
    private const array UNKNOWN_GOODS = ['status', 'resolution_note'];
    private const array LINE = [
        'id', 'notice_id', 'package_id', 'package_number', 'item_number', 'item_name', 'origin', 'expected_quantity',
        'received_quantity', 'damaged_quantity', 'on_hold_quantity', 'purchase_order_number', 'purchase_order_line',
    ];
    private const array VALUE = ['value_amount' => 1, 'value_currency' => 1];
    private const array FILE = [
        'id', 'channel_code', 'original_name', 'status', 'attempt_count', 'received_at', 'finished_at',
        'rejection_reason', 'owners',
    ];
    private const array FILE_ERROR = [
        'id', 'attempt', 'owner_id', 'line_number', 'field', 'received_value', 'code', 'message', 'created_at', 'new_item',
    ];

    /** @param array<string, mixed> $shipment @return array<string, mixed> */
    public static function shipment(array $shipment): array
    {
        $json = ReceivingJson::shipmentWithPackages($shipment);

        return ['notices' => self::extended($json['notices'], self::NOTICE, 'closing_note', $shipment['notices'])] + $json;
    }

    /** @param array<string, mixed> $differences @return array<string, mixed> */
    public static function differences(array $differences): array
    {
        $json = ReceivingJson::differences($differences);

        return ['unknown_goods' => self::extended(
            $json['unknown_goods'],
            self::UNKNOWN_GOODS,
            'resolution_note',
            $differences['unknown_goods'],
        )] + $json;
    }

    /** @param array<string, mixed> $package @return array<string, mixed> */
    public static function package(array $package): array
    {
        return ReceivingJson::package($package) + [
            'source' => $package['source'],
            'lines' => array_map(
                static fn (array $line): array => ReceivingJson::pick(self::LINE, $line) + array_intersect_key($line, self::VALUE),
                $package['lines'],
            ),
        ];
    }

    /** @param array<string, mixed> $page @return array<string, mixed> */
    public static function filePage(array $page): array
    {
        return ['files' => array_map(self::fileFields(...), $page['files'])] + $page;
    }

    /** @param array<string, mixed> $file @return array<string, mixed> */
    public static function file(array $file): array
    {
        return self::fileFields($file) + [
            'errors' => ['rows' => ReceivingJson::each(self::FILE_ERROR, $file['errors']['rows'])] + $file['errors'],
        ];
    }

    /** @param array<string, mixed> $file @return array<string, mixed> */
    private static function fileFields(array $file): array
    {
        return ReceivingJson::pick(self::FILE, $file + ['rejection_reason' => null]);
    }

    /**
     * @param list<array<string, mixed>> $rows a már elkészült elemek
     * @param list<string> $fields a további mezők
     * @param string $hidden az a mező, amelyet nem mindenki kap meg
     * @param list<array<string, mixed>> $source az elemek adatai, azonos sorrendben
     * @return list<array<string, mixed>>
     */
    private static function extended(array $rows, array $fields, string $hidden, array $source): array
    {
        return array_map(
            static fn (array $row, array $data): array => $row + ReceivingJson::pick($fields, $data + [$hidden => null]),
            $rows,
            $source,
        );
    }
}
