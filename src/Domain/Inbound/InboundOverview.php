<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

use App\Domain\Item\ItemRepository;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Input;
use App\Domain\Shared\NotFoundException;
use App\Domain\Shared\Page;
use App\Domain\Shared\ValidationException;
use App\Domain\Stock\PackageItemFinder;
use App\Domain\Stock\ReceiptTargets;
use App\Domain\Tenant\OwnerRepository;
use App\Domain\User\Actor;
use App\Domain\User\Permission;
use App\Interface\Parser\FileErrorCode;

/**
 * Lekérdezések a felülethez, tulajdonosi szűréssel. Közös szállítmányból és fájlból mindenki csak a látható
 * tulajdonosok adatait kapja; az idegen és a nem létező rekord válasza azonos. A tételérték és a pénznem csak
 * inbound.view_value joggal szerepel a válaszban.
 */
final readonly class InboundOverview
{
    public function __construct(
        private InboundQueryRepository $queries,
        private CountPendingParts $countPending,
        private ItemRepository $items,
        private NoticeRepository $notices,
        private PackageItemFinder $packageItems,
        private ReceiptTargets $targets,
        private OwnerRepository $tenants,
    ) {
    }

    /** Szállítmányok az avizóikkal, egyetlen állapotra szűrve. @return list<array<string, mixed>> */
    public function shipments(Actor $actor, ?NoticeStatus $status = null, Page $page = new Page()): array
    {
        return $this->shipmentRows(self::owners($actor), $status === null ? [] : [$status], null, $page);
    }

    /**
     * Egy lap a szállítmányok listájából, a szűrésnek megfelelők számával. Az állapotszűrő a látható avizókra vonatkozik;
     * a szállítmány ilyenkor is minden látható avizójával szerepel.
     *
     * @param list<NoticeStatus> $statuses üres: mindegyik
     * @param string|null $search a szállítmányazonosító vagy a rendszám részlete
     * @return array{shipments: list<array<string, mixed>>, page: int, size: int, total: int}
     */
    public function shipmentPage(
        Actor $actor,
        array $statuses = [],
        ?string $search = null,
        Page $page = new Page(),
    ): array {
        $owners = self::owners($actor);

        return [
            'shipments' => $this->shipmentRows($owners, $statuses, $search, $page),
            'page' => $page->number,
            'size' => $page->size,
            'total' => $this->queries->countShipments($owners, $statuses, $search),
        ];
    }

    /** Egy szállítmány a látható avizóival és kollijaival. @return array<string, mixed> */
    public function shipment(Actor $actor, int $shipmentId): array
    {
        $owners = self::owners($actor);
        $shipment = $this->queries->shipment($owners, $shipmentId) ?? throw NoticeLocks::shipmentNotFound();

        return $shipment + [
            'notices' => self::withoutHiddenText(
                $owners,
                'closing_note',
                ...$this->queries->noticesOf($owners, [$shipmentId]),
            ),
            'packages' => $this->queries->packagesOfShipment($owners, $shipmentId),
        ];
    }

    /**
     * A kipakolásra váró kollik, a legrégebben átvett elöl.
     *
     * @param string|null $number pontos kolliazonosító; több szállítmányban is előfordulhat
     * @return array{packages: list<array<string, mixed>>, page: int, size: int, total: int}
     */
    public function waitingPackages(Actor $actor, ?string $number = null, Page $page = new Page()): array
    {
        $owners = self::owners($actor);
        $number = $number === null ? null : Input::text($number, 'Kolliazonosító');

        return [
            'packages' => $this->queries->waitingPackages($owners, $number, $page),
            'page' => $page->number,
            'size' => $page->size,
            'total' => $this->queries->countWaitingPackages($owners, $number),
        ];
    }

    /**
     * Beérkezett, betárolásra váró áru tulajdonosonként és cikkenként, az okmány szerint. Nem készlet.
     *
     * @return array{items: list<array<string, mixed>>, page: int, size: int, total: int}
     */
    public function pendingItems(Actor $actor, Page $page = new Page()): array
    {
        $owners = self::owners($actor);

        return [
            'items' => $this->queries->pendingItems($owners, $page),
            'page' => $page->number,
            'size' => $page->size,
            'total' => $this->queries->countPendingItems($owners),
        ];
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
                $this->unknownGoods($owners, $notice['shipment_id'], false),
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

        $items = self::byItem($lines);
        $known = $this->items->findAll(array_column($items, 'item_id'));
        $targets = $this->targets->ofPackage($packageId, array_map(
            static fn (array $item): array => [
                'item' => $known[$item['item_id']],
                'advised' => $item['origin'] === 'ADVISED',
            ],
            $items,
        ));

        return $package + [
            'items' => array_map(static fn (array $item): array => $item + $targets[$item['item_id']], $items),
            'lines' => self::withoutHiddenValue($actor, $lines),
        ];
    }

    /**
     * A beolvasott cikk a kolliban: a tételei összesítve, és hogy hová kell vinni. A kódot a készletre vétel szabálya oldja fel, és a hibái is
     * azonosak; ismert, de a kolliban nem szereplő cikknél a hiba a cikket is megnevezi.
     *
     * @return array<string, mixed>
     */
    public function packageItem(Actor $actor, int $packageId, string $code): array
    {
        $owners = self::owners($actor);
        $package = $this->visiblePackage($owners, $packageId);
        $itemId = $this->packageItems->itemId($package['owner_id'], $packageId, Input::text($code, 'Cikk'));
        $lines = $this->queries->lines($owners, $packageId, $itemId);
        $item = $this->items->find($itemId);
        if ($lines === [] || $item === null) {
            throw PackageItemFinder::notOnNotice(
                ['known_item' => true, 'item_number' => $item?->itemNumber, 'item_name' => $item?->name],
            );
        }

        $summary = self::byItem($this->withoutCountPending($lines))[0];

        return $summary + $this->targets->of(
            $item,
            $summary['origin'] === 'ADVISED',
            function () use ($package, $packageId): void {
                $this->notices->find($package['notice_id'])
                    ?->assertStatus(NoticeStatus::Receiving, NoticeStatus::Announced);
                $this->notices->findPackage($packageId)?->assertArrived();
            },
        );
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
     * @param bool $withResolvedGoods a már lezárt ismeretlenáru-jelzések is
     * @return array{missing_packages: list<array<string, mixed>>, packages_not_done: list<array<string, mixed>>, packages_without_stock: list<array<string, mixed>>, lines: list<array<string, mixed>>, unknown_goods: list<array<string, mixed>>}
     */
    public function differences(Actor $actor, int $shipmentId, bool $withResolvedGoods = false): array
    {
        $owners = self::owners($actor);
        if ($this->queries->noticesOf($owners, [$shipmentId]) === []) {
            throw NoticeLocks::shipmentNotFound();
        }

        return [
            'missing_packages' => $this->queries->missingPackages($owners, $shipmentId),
            'packages_not_done' => $this->queries->packagesNotDone($owners, $shipmentId),
            'packages_without_stock' => $this->queries->packagesWithoutStock($owners, $shipmentId),
            'lines' => self::withoutHiddenValue(
                $actor,
                $this->withoutCountPending($this->queries->differingLines($owners, $shipmentId)),
            ),
            'unknown_goods' => $this->unknownGoods($owners, $shipmentId, !$withResolvedGoods),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function files(Actor $actor, ?InboundFileStatus $status = null, Page $page = new Page()): array
    {
        $owners = self::owners($actor);

        return $this->withFileOwners($owners, $this->queries->files($owners, $status, $page));
    }

    /**
     * Egy lap a fájlok listájából, a szűrésnek megfelelők számával.
     *
     * @return array{files: list<array<string, mixed>>, page: int, size: int, total: int}
     */
    public function filePage(Actor $actor, ?InboundFileStatus $status = null, Page $page = new Page()): array
    {
        return [
            'files' => $this->files($actor, $status, $page),
            'page' => $page->number,
            'size' => $page->size,
            'total' => $this->queries->countFiles(self::owners($actor), $status),
        ];
    }

    /** Látja-e a felhasználó a fájlt. */
    public function canSeeFile(Actor $actor, int $fileId): bool
    {
        return $this->queries->file($actor->visibleOwnerIds(), $fileId) !== null;
    }

    /**
     * Egy fájl a tulajdonosaival és egy lapnyi hibájával. A new_item az ismeretlen cikk felvételéhez kitölthető adat,
     * ha a felhasználó a tulajdonoshoz cikket vehet fel; egyébként null.
     *
     * @return array<string, mixed>
     */
    public function file(Actor $actor, int $fileId, Page $page = new Page()): array
    {
        $file = $this->fileErrors($actor, $fileId, $page);
        $owners = self::owners($actor);
        $unknown = array_any($file['errors'], static fn (array $e): bool => $e['code'] === FileErrorCode::ItemUnknown->value);
        $manageable = $unknown ? array_column($this->tenants->active($actor->itemOwnerIds()), 'id') : [];

        return [
            'errors' => [
                'rows' => array_map(
                    static fn (array $error): array => $error + ['new_item' => self::newItem($error, $manageable)],
                    $file['errors'],
                ),
                'page' => $page->number,
                'size' => $page->size,
                'total' => $this->queries->countFileErrors($owners, $fileId),
            ],
        ] + $this->withFileOwners($owners, [$file])[0];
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

    /** @param list<int>|null $owners @param list<array<string, mixed>> $files @return list<array<string, mixed>> */
    private function withFileOwners(?array $owners, array $files): array
    {
        $affected = [];
        foreach ($this->queries->ownersOfFiles($owners, array_column($files, 'id')) as $owner) {
            $affected[$owner['file_id']][] = ['id' => $owner['id'], 'code' => $owner['code'], 'name' => $owner['name']];
        }

        return array_map(
            static fn (array $file): array => $file + ['owners' => $affected[$file['id']] ?? []],
            self::withoutHiddenText($owners, 'rejection_reason', ...$files),
        );
    }

    /**
     * @param array<string, mixed> $error
     * @param list<int> $manageable akikhez a felhasználó cikket vehet fel
     * @return array{owner_id: int, item_number: string}|null
     */
    private static function newItem(array $error, array $manageable): ?array
    {
        if ($error['code'] !== FileErrorCode::ItemUnknown->value || !in_array($error['owner_id'], $manageable, true)) {
            return null;
        }
        try {
            return [
                'owner_id' => $error['owner_id'],
                'item_number' => Input::itemNumber($error['received_value'] ?? ''),
            ];
        } catch (ValidationException) {
            // A kapott érték cikkszámnak nem használható.
            return null;
        }
    }

    /** @param list<int>|null $owners @return list<array<string, mixed>> */
    private function unknownGoods(?array $owners, int $shipmentId, bool $onlyOpen): array
    {
        return self::withoutHiddenText(
            $owners,
            'resolution_note',
            ...$this->queries->unknownGoods($owners, $shipmentId, $onlyOpen),
        );
    }

    /**
     * @param list<int>|null $owners
     * @param list<NoticeStatus> $statuses
     * @return list<array<string, mixed>>
     */
    private function shipmentRows(?array $owners, array $statuses, ?string $search, Page $page): array
    {
        $shipments = $this->queries->shipments($owners, $statuses, $search, $page);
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
