<?php

declare(strict_types=1);

namespace App\Domain\Stock;

use App\Domain\Item\Item;
use App\Domain\Item\ItemRepository;
use App\Domain\Item\ItemStatus;
use App\Domain\Location\Location;
use App\Domain\Location\LocationRepository;
use App\Domain\Location\LocationStatus;
use App\Domain\Location\LocationType;
use App\Domain\Shared\ConflictException;
use App\Domain\Shared\ErrorCode;
use App\Domain\Stock\Gateway\PickingGateway;

/**
 * A mozgások közös feltételei. Könyveléskor minden ellenőrzés már zárolt tárhelyet és cikket kap, és zárolva olvas
 * (StockLocks); a lekérdezések ugyanezeket a szabályokat zárolás nélkül futtatják (StockReads), ezért nem térhetnek el.
 */
final readonly class StockRules
{
    public function __construct(
        private StockState $state,
        private StockRepository $stock,
        private LocationRepository $locations,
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

    /** Átvételi zóna: bármennyi kolli állhat benne, bármelyik tulajdonosé. */
    public static function assertZone(Location $location): void
    {
        self::assertType($location, LocationType::Receiving);
        if ($location->status !== LocationStatus::Active) {
            throw self::statusNotAllowed($location);
        }
    }

    /**
     * Összerendelés nélküli hely (NEW_PART, BLOCKED): egyszerre egyetlen cikk állhat rajta, bármelyik, a típusnál
     * engedett állapotban (spec-01, 4.1). A rendszerben üres helyet is foglalja a más cikkhez tartozó nyitott feladat,
     * mert az áru oda tart vagy onnan indul. Emiatt az elindított feladat igazolása sem akadhat el azon, hogy közben más
     * cikk került a helyre.
     */
    public function assertUnassignedTarget(Location $location, LocationType $type, Item $item): void
    {
        $this->assertTarget($location, $type, $item->ownerId);
        $tasks = $this->state->openTasksAt($location->id);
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
            $this->state->openTasksAt($location->id),
            static fn (TransferTask $task): bool => $task->id !== $ownTaskId,
        );
        if ($held
            || $location->ownerId !== null
            || $this->state->isAssigned($location->id)
            || $this->state->hasStockAt($location->id)
        ) {
            throw new ConflictException(
                ErrorCode::LocationNotFree,
                "A(z) {$location->barcode} tárhely időközben foglalt lett, vagy nem szabad. Válasszon másikat.",
                ['location' => $location->barcode],
            );
        }
    }

    /**
     * Kifutó cikk nem avizált tételként, valamint kivezetett cikk áruja visszatartandó (spec-01, 3.6): a kolliból csak
     * zárolt helyre kerülhet.
     */
    public static function isOnHold(Item $item, bool $advised): bool
    {
        return $item->status === ItemStatus::Discontinued || ($item->status === ItemStatus::PhasingOut && !$advised);
    }

    /** A kolliból készletre vett áru végleges helye az állapota és az összerendelés szerint (spec-01, 3.2). */
    public function assertReceiptTarget(ItemContext $context, Location $target, StockStatus $status): void
    {
        if ($status !== StockStatus::Available) {
            // A cikk nyitott jelzése és áthelyezése ezt nem akadályozza: a standard helyet nem érinti.
            $this->assertUnassignedTarget($target, LocationType::Blocked, $context->item);

            return;
        }
        $this->assertMovable($context);
        $this->assertPutawayTarget($context, $target);
    }

    /** Betárolás kiinduló oldala: mozgatható cikk használható NEW_PART helyen, kijelölt standard hellyel. */
    public function assertPutawaySource(ItemContext $context, Location $source): void
    {
        $this->assertMovable($context);
        $this->assertSource($source);
        if ($context->item->status === ItemStatus::Discontinued) {
            throw self::itemStatusNotAllowed($context, 'nem tárolható be');
        }
        if ($context->assignment === null) {
            throw new ConflictException(
                ErrorCode::ItemHasNoLocation,
                'A cikknek még nincs standard tárhelye, előbb a trouble shooternek kell kijelölnie.',
            );
        }
    }

    /** A cikk csak a saját standard helyére kerülhet; ha még nincs ilyen, NEW_PART helyre. */
    public function assertPutawayTarget(ItemContext $context, Location $target): void
    {
        $ownerId = $context->item->ownerId;
        $standardId = $context->assignment?->locationId;
        if ($standardId === null) {
            $this->assertUnassignedTarget($target, LocationType::NewPart, $context->item);

            return;
        }
        if ($standardId !== $target->id) {
            $barcode = $this->locations->find($standardId)?->barcode;
            throw new ConflictException(
                ErrorCode::WrongLocation,
                "A cikk helye: {$barcode}.",
                ['expected_location' => $barcode],
            );
        }
        $this->assertTarget($target, LocationType::Storage, $ownerId);
    }

    /** A beolvasott cikk áll az új cikk helyen. */
    public function assertStockedItem(?StockRow $row, Location $source): StockRow
    {
        return $row ?? throw new ConflictException(
            ErrorCode::WrongItem,
            "Nem ez a cikk áll a(z) {$source->barcode} helyen.",
            ['location' => $source->barcode],
        );
    }

    /** Standard hely kijelölésének kiinduló oldala; a méreteket és a már meglévő helyet a hívó vizsgálja. */
    public function assertAssignmentSource(ItemContext $context, Location $source): void
    {
        $this->assertMovable($context);
        $this->assertSource($source);
        if ($context->item->status === ItemStatus::Discontinued) {
            throw self::itemStatusNotAllowed($context, 'standard tárhely nem jelölhető ki');
        }
    }

    /** A kijelölés a teljes mennyiséget viszi, ezért a helyén nyitott feladat nem foglalhat belőle. */
    public function assertUnreservedStock(ItemContext $context, StockRow $row, Location $source): StockRow
    {
        $row = $this->assertFreeQuantity($row, 1, $source);
        if ($row->reservedQuantity > 0) {
            throw self::openTaskOnLocation($source, array_keys(array_filter(
                $context->openTasks,
                static fn (TransferTask $task): bool => $task->sourceLocationId === $source->id,
            )));
        }

        return $row;
    }

    /** „Nem fér el” jelzés; a standard hely meglétét a hívó vizsgálja, az állapota nem számít. */
    public function assertReportable(ItemContext $context, bool $advised): void
    {
        $this->assertMovable($context);
        if (self::isOnHold($context->item, $advised)) {
            throw self::itemStatusNotAllowed($context, 'az áru visszatartott, zárolt helyre kell vinni');
        }
    }

    /**
     * A cikk teljes készletének elvitele a standard helyéről, vagy üres helynél az összerendelés áthelyezése. A lezárt
     * hely kiüríthető.
     */
    public function assertTransferCanStart(ItemContext $context, Location $source, PickingGateway $picking): void
    {
        $this->assertSource($source, lockedAllowed: true);
        if ($picking->hasStartedPick($context->item->ownerId, $context->item->id, $source->id)) {
            throw new ConflictException(
                ErrorCode::PickInProgress,
                "A(z) {$source->barcode} helyen megkezdett szedés van, előbb azt kell befejezni.",
                ['location' => $source->barcode],
            );
        }
        $taskIds = array_keys($this->state->openTasksAt($source->id));
        if ($taskIds !== []) {
            throw self::openTaskOnLocation($source, $taskIds);
        }
    }

    /** Zárolás indításának kiinduló oldala, a zárolt hely és a mennyiség nélkül. */
    public function assertBlockSource(ItemContext $context, Location $source): void
    {
        $this->assertMovable($context);
        $this->assertSource($source);
    }

    public function assertBlockConfirmable(ItemContext $context, Location $source, Location $target): void
    {
        $this->assertBlockSource($context, $source);
        $this->assertUnassignedTarget($target, LocationType::Blocked, $context->item);
    }

    /** Feloldás indításának kiinduló oldala, a célhely és a mennyiség nélkül. */
    public function assertUnblockSource(ItemContext $context, Location $source): void
    {
        $this->assertMovable($context);
        $this->assertSource($source);
        $status = $context->item->status;
        if ($status === ItemStatus::Discontinued
            || ($status === ItemStatus::PhasingOut && $context->assignment === null)
        ) {
            throw self::itemStatusNotAllowed($context, 'nem oldható fel');
        }
    }

    public function assertUnblockConfirmable(ItemContext $context, Location $source, Location $target): void
    {
        $this->assertUnblockSource($context, $source);
        if ($context->assignment !== null && $target->type === LocationType::NewPart) {
            $barcode = $this->locations->find($context->assignment->locationId)?->barcode;
            throw new ConflictException(
                ErrorCode::WrongLocation,
                "A cikk időközben standard tárhelyet kapott: {$barcode}. A feloldást le kell mondani, "
                . 'majd újra kell indítani.',
                ['expected_location' => $barcode],
            );
        }
        $this->assertPutawayTarget($context, $target);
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

    public static function itemStatusNotAllowed(ItemContext $context, string $consequence): ConflictException
    {
        return new ConflictException(
            ErrorCode::ItemStatusNotAllowed,
            "A cikk állapota {$context->item->status->label()}: {$consequence}.",
            ['status' => $context->item->status->value],
        );
    }

    /** @param list<int> $taskIds */
    private static function openTaskOnLocation(Location $location, array $taskIds): ConflictException
    {
        return new ConflictException(
            ErrorCode::OpenTaskOnLocation,
            "A(z) {$location->barcode} helyet nyitott zárolás, feloldás vagy áthelyezés érinti. "
            . 'Előbb azt kell befejezni vagy lemondani.',
            ['location' => $location->barcode, 'task_ids' => $taskIds],
        );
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
