<?php

declare(strict_types=1);

namespace App\Domain\Stock;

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

    /** Átvételi hely: más tulajdonos kint lévő áruja a rendszerben üres helyet is foglalja. */
    public function assertReceivingTarget(Location $location, int $ownerId): void
    {
        $this->assertTarget($location, LocationType::Receiving, $ownerId);
        foreach ($this->locks->openTasksAt($location->id) as $task) {
            if ($task->ownerId !== $ownerId) {
                throw self::notUsable($location);
            }
        }
    }

    /** Zárolt áru helye: a még úton lévő zárolás tulajdonosa is számít. */
    public function assertBlockedTarget(Location $location, int $ownerId): void
    {
        $this->assertTarget($location, LocationType::Blocked, $ownerId);
        foreach ($this->locks->openTasksAt($location->id) as $task) {
            if ($task->ownerId !== $ownerId) {
                throw self::notUsable($location);
            }
        }
    }

    /**
     * Szabad standard hely: aktív, nincs összerendelése, készlete és rá mutató nyitott feladata.
     *
     * @param int|null $ownTaskId a feladat, amely éppen erre a helyre érkezik
     * @param int|null $unblockedItemId az ezt a cikket ide feloldó feladatok nem akadályok
     */
    public function assertFreeStorage(
        Location $location,
        int $ownerId,
        ?int $ownTaskId = null,
        ?int $unblockedItemId = null,
    ): void {
        $this->assertTarget($location, LocationType::Storage, $ownerId);

        $held = array_any(
            $this->locks->openTasksAt($location->id),
            static fn (TransferTask $task): bool => $task->id !== $ownTaskId
                && !($task->type === TaskType::Unblock && $task->itemId === $unblockedItemId),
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
