<?php

declare(strict_types=1);

namespace App\Domain\Stock;

use App\Domain\Item\Item;
use App\Domain\Item\ItemRepository;
use App\Domain\Location\Location;
use App\Domain\Location\LocationAssignmentRepository;
use App\Domain\Location\LocationStatus;
use App\Domain\Location\LocationType;
use App\Domain\Shared\ConflictException;
use App\Domain\Shared\ErrorCode;

/** A mozgások közös feltételei. Minden ellenőrzés már zárolt tárhelyet és cikket kap. */
final readonly class StockRules
{
    public function __construct(
        private StockLocks $locks,
        private StockRepository $stock,
        private LocationAssignmentRepository $assignments,
        private ItemRepository $items,
    ) {
    }

    /** Nyitott „nem fér el” jelzés vagy teljes áthelyezés mellett a cikk nem mozgatható. */
    public function assertMovable(ItemContext $context): void
    {
        $this->assertNoOpenReport($context);
        $transfer = $context->openFullTransfer();
        if ($transfer !== null) {
            throw new ConflictException(
                ErrorCode::ItemInTransfer,
                'A cikk áthelyezése folyamatban van, a művelet a befejezéséig vár.',
                ['task_id' => $transfer->id],
            );
        }
    }

    public function assertNoOpenReport(ItemContext $context): void
    {
        if ($context->openReport !== null) {
            throw new ConflictException(
                ErrorCode::ItemHasNoFitReport,
                'A cikkre nyitott „nem fér el” jelzés van, a lezárásáig nem mozgatható.',
                ['report_id' => $context->openReport->id],
            );
        }
    }

    /** Lezárt helyről csak a teljes készlet áthelyezése viheti el az árut. */
    public function assertSource(Location $location, bool $lockedAllowed = false): void
    {
        if ($location->status !== LocationStatus::Active
            && !($lockedAllowed && $location->status === LocationStatus::Locked)
        ) {
            throw self::statusNotAllowed($location);
        }
    }

    public function assertTarget(Location $location, LocationType $type, int $ownerId): void
    {
        self::assertType($location, $type);
        if ($location->ownerId !== null && $location->ownerId !== $ownerId) {
            throw self::notUsable($location);
        }
        if ($location->status !== LocationStatus::Active) {
            throw self::statusNotAllowed($location);
        }
    }

    /**
     * Összerendelés nélküli hely (RECEIVING, NEW_PART, BLOCKED): egyszerre egyetlen cikk állhat rajta, bármelyik, a
     * típusnál engedett állapotban (spec-01, 4.1). A rendszerben üres helyet is foglalja a más cikkhez tartozó nyitott
     * feladat: az áru oda tart, onnan indul, vagy kivételes betárolás után fizikailag még ott áll. Emiatt az elindított
     * feladat igazolása és lemondása sem akadhat el azon, hogy közben más cikk került a helyre.
     */
    public function assertUnassignedTarget(Location $location, LocationType $type, Item $item): void
    {
        $this->assertTarget($location, $type, $item->ownerId);
        $tasks = $this->locks->openTasksAt($location->id);
        // Az összes feladat tulajdonosa előbb: más tulajdonos áruja nem nevezhető meg.
        if (!array_all($tasks, static fn (TransferTask $task): bool => $task->ownerId === $item->ownerId)) {
            throw self::notUsable($location);
        }
        $otherId = $this->stock->otherItemIdAt($location->id, $item->id)
            ?? array_find($tasks, static fn (TransferTask $task): bool => $task->itemId !== $item->id)?->itemId;
        if ($otherId !== null) {
            $number = $this->items->find($otherId)?->itemNumber;
            throw new ConflictException(
                ErrorCode::LocationHasOtherItem,
                "A(z) {$location->barcode} helyen már más cikk áll: {$number}. Válasszon másik helyet.",
                ['location' => $location->barcode, 'item_number' => $number],
            );
        }
    }

    /**
     * Szabad standard hely: aktív, nincs összerendelése, készlete és rá mutató nyitott feladata.
     *
     * @param int|null $ownTaskId a feladat, amely éppen erre a helyre érkezik
     */
    public function assertFreeStorage(Location $location, int $ownerId, ?int $ownTaskId = null): void
    {
        $this->assertTarget($location, LocationType::Storage, $ownerId);

        $held = array_any(
            $this->locks->openTasksAt($location->id),
            static fn (TransferTask $task): bool => $task->id !== $ownTaskId,
        );
        if ($held
            || $location->ownerId !== null
            || $this->assignments->lockExistsForLocation($location->id)
            || $this->stock->lockExistsAtLocation($location->id)
        ) {
            throw new ConflictException(
                ErrorCode::LocationNotFree,
                "A(z) {$location->barcode} tárhely időközben foglalt lett, vagy nem szabad. Válasszon másikat.",
                ['location' => $location->barcode],
            );
        }
    }

    /** A helyen a tulajdonos áruja áll, vagy az ő cikkéhez van rendelve. */
    public function assertHeldBy(Location $location, int $ownerId): void
    {
        if ($location->ownerId !== $ownerId) {
            throw self::notUsable($location);
        }
    }

    public function assertScanned(Location $expected, string $barcode): void
    {
        if ($expected->barcode !== $barcode) {
            throw new ConflictException(
                ErrorCode::WrongLocation,
                "Nem ez a várt tárhely. A várt hely: {$expected->barcode}.",
                ['expected_location' => $expected->barcode],
            );
        }
    }

    public function assertFreeQuantity(?StockRow $row, int $quantity, Location $location): StockRow
    {
        $free = $row?->free() ?? 0;
        if ($row === null || $free < $quantity) {
            throw self::insufficient($location, $free, $quantity);
        }

        return $row;
    }

    public static function insufficient(Location $location, int $free, int $requested): ConflictException
    {
        return new ConflictException(
            ErrorCode::InsufficientStock,
            "Nincs elég szabad készlet a cikkből a(z) {$location->barcode} helyen: "
            . "szabad {$free} db, kért {$requested} db.",
            ['location' => $location->barcode, 'free' => $free, 'requested' => $requested],
        );
    }

    public static function assertType(Location $location, LocationType ...$allowed): void
    {
        if (!in_array($location->type, $allowed, true)) {
            $labels = implode(' vagy ', array_map(static fn (LocationType $t): string => $t->label(), $allowed));
            throw new ConflictException(
                ErrorCode::LocationWrongType,
                "A(z) {$location->barcode} tárhely típusa nem megfelelő. Elvárt: {$labels} hely.",
                ['location' => $location->barcode],
            );
        }
    }

    private static function statusNotAllowed(Location $location): ConflictException
    {
        return new ConflictException(
            ErrorCode::LocationStatusNotAllowed,
            "A(z) {$location->barcode} tárhely most nem használható: {$location->status->label()}.",
            ['location' => $location->barcode, 'status' => $location->status->value],
        );
    }

    /** A másik tulajdonos kiléte nem derülhet ki. */
    private static function notUsable(Location $location): ConflictException
    {
        return new ConflictException(
            ErrorCode::LocationNotUsable,
            'A tárhely nem használható ehhez az áruhoz.',
            ['location' => $location->barcode],
        );
    }
}
