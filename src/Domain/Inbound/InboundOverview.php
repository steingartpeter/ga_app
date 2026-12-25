<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\NotFoundException;
use App\Domain\Shared\Page;
use App\Domain\User\Actor;
use App\Domain\User\Permission;

/**
 * Lekérdezések a felülethez, tulajdonosi szűréssel. Közös szállítmányból és fájlból mindenki csak a látható
 * tulajdonosok adatait kapja; az idegen és a nem létező rekord válasza azonos. A tételérték és a pénznem csak
 * inbound.view_value joggal szerepel a válaszban.
 */
final readonly class InboundOverview
{
    public function __construct(private InboundQueryRepository $queries, private CountPendingParts $countPending)
    {
    }

    /**
     * Szállítmányok az avizóikkal. Az állapotszűrő a látható avizókra vonatkozik.
     *
     * @return list<array<string, mixed>>
     */
    public function shipments(Actor $actor, ?NoticeStatus $status = null, Page $page = new Page()): array
    {
        $owners = self::owners($actor);
        $shipments = $this->queries->shipments($owners, $status, $page);
        $notices = [];
        foreach ($this->queries->noticesOf($owners, array_column($shipments, 'id')) as $notice) {
            $notices[$notice['shipment_id']][] = $notice;
        }

        return array_map(
            static fn (array $shipment): array => $shipment + [
                'notices' => self::withoutHiddenText($owners, 'closing_note', ...$notices[$shipment['id']]),
            ],
            $shipments,
        );
    }

    /** Egy avizó a kollijaival és azok haladásával. @return array<string, mixed> */
    public function notice(Actor $actor, int $noticeId): array
    {
        $owners = self::owners($actor);
        $notice = $this->queries->notice($owners, $noticeId)
            ?? throw new NotFoundException(ErrorCode::NoticeNotFound, 'Az avizó nem található.');

        return self::withoutHiddenText($owners, 'closing_note', $notice)[0] + [
            'packages' => $this->queries->packagesOfNotice($owners, $noticeId),
            'unknown_goods' => array_values(array_filter(
                $this->queries->unknownGoods($owners, $notice['shipment_id'], false),
                static fn (array $goods): bool => $goods['notice_id'] === $noticeId,
            )),
        ];
    }

    /**
     * Egy kolli: a haladása (received_line_count / line_count), cikkenként összesített mennyiségei a dolgozónak, és a
     * tételei beszerzési hivatkozással.
     *
     * @return array<string, mixed>
     */
    public function package(Actor $actor, int $packageId): array
    {
        $owners = self::owners($actor);
        $package = $this->visiblePackage($owners, $packageId);
        $lines = $this->withoutCountPending($this->queries->lines($owners, $packageId));

        return $package + ['items' => self::byItem($lines), 'lines' => self::withoutHiddenValue($actor, $lines)];
    }

    /** A kolli könyvelt átvételei, a javításuk kiválasztásához. @return list<array<string, mixed>> */
    public function receipts(Actor $actor, int $packageId): array
    {
        $owners = self::owners($actor);
        $this->visiblePackage($owners, $packageId);

        return $this->queries->receipts($owners, $packageId);
    }

    /**
     * A szállítmány eltérései: a befejezés előtti figyelmeztetéshez és az eltérések lezárásához.
     *
     * @return array{missing_packages: list<array<string, mixed>>, packages_without_stock: list<array<string, mixed>>, lines: list<array<string, mixed>>, unknown_goods: list<array<string, mixed>>}
     */
    public function differences(Actor $actor, int $shipmentId): array
    {
        $owners = self::owners($actor);
        if ($this->queries->noticesOf($owners, [$shipmentId]) === []) {
            throw NoticeLocks::shipmentNotFound();
        }

        return [
            'missing_packages' => $this->queries->missingPackages($owners, $shipmentId),
            'packages_without_stock' => $this->queries->packagesWithoutStock($owners, $shipmentId),
            'lines' => self::withoutHiddenValue(
                $actor,
                $this->withoutCountPending($this->queries->differingLines($owners, $shipmentId)),
            ),
            'unknown_goods' => $this->queries->unknownGoods($owners, $shipmentId, true),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function files(Actor $actor, ?InboundFileStatus $status = null, Page $page = new Page()): array
    {
        $owners = self::owners($actor);
        $files = $this->queries->files($owners, $status, $page);
        $affected = [];
        foreach ($this->queries->ownersOfFiles($owners, array_column($files, 'id')) as $owner) {
            $affected[$owner['file_id']][] = ['id' => $owner['id'], 'code' => $owner['code'], 'name' => $owner['name']];
        }

        return array_map(
            static fn (array $file): array => $file + ['owners' => $affected[$file['id']] ?? []],
            self::withoutHiddenText($owners, 'rejection_reason', ...$files),
        );
    }

    /** Egy fájl hibái, a korábbi próbálkozásoké is. @return array<string, mixed> */
    public function fileErrors(Actor $actor, int $fileId, Page $page = new Page()): array
    {
        $owners = self::owners($actor);
        $file = $this->queries->file($owners, $fileId)
            ?? throw new NotFoundException(ErrorCode::FileNotFound, 'A fájl nem található.');

        return self::withoutHiddenText($owners, 'rejection_reason', $file)[0] + ['errors' => $this->queries->fileErrors($owners, $fileId, $page)];
    }

    /** @return list<int>|null */
    private static function owners(Actor $actor): ?array
    {
        $actor->requireAny(Permission::StockView, Permission::StockViewAll);

        return $actor->visibleOwnerIds();
    }

    /** @param list<int>|null $owners @return array<string, mixed> */
    private function visiblePackage(?array $owners, int $packageId): array
    {
        return $this->queries->package($owners, $packageId)
            ?? throw new NotFoundException(ErrorCode::PackageNotFound, 'A kolli nem található.');
    }

    /**
     * Az elvetés indoka és a lezárás megjegyzése szabad szöveg, amely több tulajdonosra is szólhat, ezért csak a mindent
     * látó kapja meg. A közös és a saját szállítmány válasza szándékosan nem tér el: abból a megosztás kiderülne.
     *
     * @param list<int>|null $owners
     * @param array<string, mixed> $rows
     * @return list<array<string, mixed>>
     */
    private static function withoutHiddenText(?array $owners, string $column, array ...$rows): array
    {
        return $owners === null ? $rows : array_map(
            static fn (array $row): array => array_diff_key($row, [$column => 1]),
            $rows,
        );
    }

    /** A sérült és a visszatartott darabból is levonja a leltárra váró tévedést. @param list<array<string, mixed>> $lines @return list<array<string, mixed>> */
    private function withoutCountPending(array $lines): array
    {
        $pending = [];
        foreach ($lines as $line) {
            if ($line['count_pending_quantity'] > 0) {
                $pending[$line['notice_id']] ??= $this->countPending->ofNotice($line['notice_id']);
            }
        }

        return array_map(static function (array $line) use ($pending): array {
            $wrong = $pending[$line['notice_id']][$line['id']] ?? [];
            $line['damaged_quantity'] -= $wrong['DAMAGED'] ?? 0;
            $line['on_hold_quantity'] -= $wrong['ON_HOLD'] ?? 0;

            return $line;
        }, $lines);
    }

    /** @param list<array<string, mixed>> $lines @return list<array<string, mixed>> az első előfordulás sorrendjében */
    private static function byItem(array $lines): array
    {
        $items = [];
        foreach ($lines as $line) {
            $id = $line['item_id'];
            $items[$id] ??= [
                'item_id' => $id,
                'item_number' => $line['item_number'],
                'item_name' => $line['item_name'],
                'item_status' => $line['item_status'],
                'origin' => $line['origin'],
                'line_count' => 0,
                'expected_quantity' => 0,
                'received_quantity' => 0,
                'damaged_quantity' => 0,
                'on_hold_quantity' => 0,
            ];
            $items[$id]['line_count']++;
            foreach (['expected_quantity', 'received_quantity', 'damaged_quantity', 'on_hold_quantity'] as $column) {
                $items[$id][$column] += $line[$column];
            }
        }

        return array_values($items);
    }

    /** @param list<array<string, mixed>> $lines @return list<array<string, mixed>> */
    private static function withoutHiddenValue(Actor $actor, array $lines): array
    {
        return $actor->can(Permission::InboundViewValue) ? $lines : array_map(
            static fn (array $line): array => array_diff_key($line, ['value_amount' => 1, 'value_currency' => 1]),
            $lines,
        );
    }
}
