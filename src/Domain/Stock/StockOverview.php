<?php

declare(strict_types=1);

namespace App\Domain\Stock;

use App\Domain\Item\Item;
use App\Domain\Location\Location;
use App\Domain\Location\LocationRepository;
use App\Domain\Location\LocationType;
use App\Domain\Shared\ConflictException;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Input;
use App\Domain\Shared\NotFoundException;
use App\Domain\Stock\Gateway\PickingGateway;
use App\Domain\User\Actor;
use App\Domain\User\Permission;
use LogicException;

/**
 * Lekérdezések a betárolás, az új cikkek, a jelzések, az áthelyezések és a zárolások képernyőihez (docs/api.md).
 *
 * Nem zárol és nem ír, ezért csak tájékoztat: a könyvelés mindent újra ellenőriz. Az akadályokat (obstacle) ugyanaz a
 * StockRules állapítja meg, mint a könyvelést. Az idegen és a nem létező rekord válasza azonos.
 */
final readonly class StockOverview
{
    private const int FREE_LOCATIONS = 50;
    private const array ITEM = ['item_id', 'item_number', 'item_name', 'item_status', 'owner_id', 'owner_name'];
    private const array SCANNED_ITEM = ['item_id', 'item_number', 'item_name'];
    private const array DIMENSIONS = ['length_mm', 'width_mm', 'height_mm', 'weight_g'];

    public function __construct(
        private StockQueryRepository $queries,
        private StockReads $reads,
        private StockRules $rules,
        private UsableLocations $usable,
        private ScannedCodes $codes,
        private StockRepository $stock,
        private LocationRepository $locations,
        private PickingGateway $picking,
    ) {
    }

    /** Egy hely tartalma. @return array<string, mixed> */
    public function location(Actor $actor, string $barcode): array
    {
        $actor->requireAny(
            Permission::PutawayConfirm,
            Permission::PutawayResolve,
            Permission::TransferStart,
            Permission::StockBlock,
        );
        $owners = self::owners($actor);
        $location = $this->codes->location($actor, Input::text($barcode, 'Tárhely'));
        $assigned = $this->queries->assignedItem($owners, $location->id);

        return [
            'barcode' => $location->barcode,
            'type' => $location->type->value,
            'status' => $location->status->value,
            'assigned_item' => $assigned === null ? null : self::pick(self::ITEM, $assigned),
            'transfer_obstacle' => $assigned === null ? null : $this->transferObstacle($assigned, $location),
            'stock' => $this->queries->stockAt($owners, $location->id),
        ];
    }

    /** Az új cikk helyen álló, beolvasott cikk betárolási célja és akadálya. @return array<string, mixed> */
    public function putawayTarget(Actor $actor, string $sourceBarcode, string $itemCode): array
    {
        $actor->requireAny(Permission::PutawayConfirm);
        $owners = self::owners($actor);
        $sourceBarcode = Input::text($sourceBarcode, 'Kiinduló hely');
        $itemCode = Input::text($itemCode, 'Cikk');
        [$source, $ownerId] = $this->codes->source($actor, $sourceBarcode, LocationType::NewPart);
        $item = $this->visibleItem($owners, $this->codes->itemId($ownerId, $itemCode));
        $context = $this->reads->item(self::itemOf($item));
        $row = $this->stock->findByKey($ownerId, $item['item_id'], $source->id, StockStatus::Available);
        $standard = $context->assignment === null ? null : $this->locationById($context->assignment->locationId);

        return self::pick(self::ITEM, $item) + [
            'source' => $source->barcode,
            'free_quantity' => $row?->free() ?? 0,
            'target' => $standard?->barcode,
            'obstacle' => Obstacle::of(function () use ($context, $source, $standard, $row): void {
                $this->rules->assertPutawaySource($context, $source);
                if ($standard !== null) {
                    $this->rules->assertPutawayTarget($context, $standard);
                }
                $this->rules->assertFreeQuantity($row, 1, $source);
            }),
        ];
    }

    /** Szabad standard helyek. @return array{locations: list<string>, total: int} */
    public function freeLocations(Actor $actor, ?string $search = null): array
    {
        $actor->requireAny(
            Permission::AssignmentCreate,
            Permission::PutawayResolve,
            Permission::TransferStart,
            Permission::TransferManage,
        );
        self::owners($actor);

        return [
            'locations' => $this->queries->freeLocations($search, self::FREE_LOCATIONS),
            'total' => $this->queries->countFreeLocations($search),
        ];
    }

    // ---------------------------------------------------------------- Új cikkek

    /** Új cikk helyen álló, standard hely nélküli cikkek. @return list<array<string, mixed>> */
    public function newParts(Actor $actor): array
    {
        $actor->requireAny(Permission::AssignmentCreate);
        $byItem = [];
        foreach ($this->queries->newPartStock(self::owners($actor)) as $row) {
            $byItem[$row['item_id']][] = $row;
        }
        $contexts = $this->reads->items(array_values(
            array_map(static fn (array $rows): Item => self::itemOf($rows[0]), $byItem),
        ));

        return array_values(array_map(
            fn (array $rows): array => $this->newPartOf($rows[0], $rows, $contexts[$rows[0]['item_id']], null),
            $byItem,
        ));
    }

    /** Egy cikk a hely kijelöléséhez; a kijelölés után is lekérdezhető. @return array<string, mixed> */
    public function newPart(Actor $actor, int $itemId): array
    {
        $actor->requireAny(Permission::AssignmentCreate);
        $owners = self::owners($actor);
        $item = $this->visibleItem($owners, $itemId);
        $context = $this->reads->item(self::itemOf($item));

        return $this->newPartOf(
            $item,
            $this->queries->newPartStock($owners, $itemId),
            $context,
            $context->assignment === null ? null : $this->locationById($context->assignment->locationId)->barcode,
        );
    }

    /** A beolvasott cikk ellenőrzése a hely kijelölése előtt, a kijelölés szabályával. @return array<string, mixed> */
    public function newPartItem(Actor $actor, int $itemId, string $sourceBarcode, string $itemCode): array
    {
        $actor->requireAny(Permission::AssignmentCreate);
        $item = $this->visibleItem(self::owners($actor), $itemId);
        $sourceBarcode = Input::text($sourceBarcode, 'Új cikk helye');
        $itemCode = Input::text($itemCode, 'Cikk');
        [$source, $ownerId] = $this->codes->source($actor, $sourceBarcode, LocationType::NewPart);
        $scannedId = $this->codes->itemId($ownerId, $itemCode);
        $this->rules->assertStockedItem(
            $scannedId === $itemId
                ? $this->stock->findByKey($ownerId, $itemId, $source->id, StockStatus::Available)
                : null,
            $source,
        );

        return self::pick(self::SCANNED_ITEM, $item);
    }

    // ---------------------------------------------------------------- Jelzések és áthelyezések

    /** A nyitott „nem fér el” jelzések, a legrégebbi elöl. @return list<array<string, mixed>> */
    public function noFitReports(Actor $actor): array
    {
        $actor->requireAny(Permission::PutawayReport, Permission::PutawayResolve);

        return array_map(self::reportOf(...), $this->queries->reports(self::owners($actor)));
    }

    /** Egy jelzés, lezárt is. @return array<string, mixed> */
    public function noFitReport(Actor $actor, int $reportId): array
    {
        $actor->requireAny(Permission::PutawayReport, Permission::PutawayResolve);
        $report = $this->queries->reports(self::owners($actor), $reportId)[0]
            ?? throw new NotFoundException(ErrorCode::ReportNotFound, 'A jelzés nem található.');
        $standardRow = $this->stock->findByKey(
            $report['owner_id'],
            $report['item_id'],
            $report['standard_location_id'],
            StockStatus::Available,
        );
        $isOpen = $report['status'] === NoFitReportStatus::Open->value;

        return self::reportOf($report) + [
            'dimensions' => self::dimensionsOf($report),
            'standard_quantity' => $standardRow->quantity ?? 0,
            'standard_reserved_quantity' => $standardRow->reservedQuantity ?? 0,
            'total_quantity' => $isOpen ? ($standardRow->quantity ?? 0) + $report['quantity'] : null,
            'closed_by' => $report['closed_by'],
            'closed_at' => $report['closed_at'],
            'transfer_id' => $report['transfer_id'],
            'obstacle' => $isOpen ? $this->resolutionObstacle($report) : null,
        ];
    }

    /** A nyitott teljes áthelyezések, a jelzésből indultak elöl. @return list<array<string, mixed>> */
    public function transfers(Actor $actor): array
    {
        $actor->requireAny(Permission::TransferConfirm, Permission::TransferStart, Permission::TransferManage);

        return array_map(self::transferOf(...), $this->queries->transfers(self::owners($actor)));
    }

    /** Egy teljes áthelyezés, lezárt is. @return array<string, mixed> */
    public function transfer(Actor $actor, int $taskId): array
    {
        $actor->requireAny(Permission::TransferConfirm, Permission::TransferStart, Permission::TransferManage);

        return self::transferOf($this->queries->transfers(self::owners($actor), $taskId)[0]
            ?? throw new NotFoundException(ErrorCode::TaskNotFound, 'A feladat nem található.'));
    }

    /** A beolvasott cikk ellenőrzése az igazolás előtt, az igazolás szabályával. @return array<string, mixed> */
    public function transferItem(Actor $actor, int $taskId, string $itemCode): array
    {
        $actor->requireAny(Permission::TransferConfirm);
        $transfer = $this->transfer($actor, $taskId);
        $this->codes->assertTransferItem($transfer['owner_id'], $transfer['item_id'], Input::text($itemCode, 'Cikk'));

        return self::pick(self::SCANNED_ITEM, $transfer);
    }

    // ---------------------------------------------------------------- Zárolás és feloldás

    /** A nyitott zárolások és feloldások, a legrégebbi elöl. @return list<array<string, mixed>> */
    public function blockingTasks(Actor $actor): array
    {
        $actor->requireAny(Permission::TransferConfirm, Permission::StockBlock);

        return array_map(self::blockingOf(...), $this->queries->blockingTasks(self::owners($actor)));
    }

    /** Egy zárolás vagy feloldás, lezárt is, az igazolás akadályával. @return array<string, mixed> */
    public function blockingTask(Actor $actor, int $taskId): array
    {
        $actor->requireAny(Permission::TransferConfirm, Permission::StockBlock);
        $task = $this->queries->blockingTasks(self::owners($actor), $taskId)[0]
            ?? throw new NotFoundException(ErrorCode::TaskNotFound, 'A feladat nem található.');

        return self::blockingOf($task) + [
            'obstacle' => TaskStatus::from($task['status'])->isOpen() ? $this->confirmationObstacle($task) : null,
        ];
    }

    /**
     * A beolvasott hely és cikk alapján induló művelet. A hely típusa dönt: standard és új cikk helyről zárolás, zárolt
     * helyről feloldás indul.
     *
     * @return array<string, mixed>
     */
    public function blockingTarget(Actor $actor, string $sourceBarcode, string $itemCode): array
    {
        $actor->requireAny(Permission::StockBlock);
        $owners = self::owners($actor);
        $sourceBarcode = Input::text($sourceBarcode, 'Forráshely');
        $itemCode = Input::text($itemCode, 'Cikk');
        [$source, $ownerId] = $this->codes->source(
            $actor,
            $sourceBarcode,
            LocationType::Storage,
            LocationType::NewPart,
            LocationType::Blocked,
        );
        $itemId = $this->codes->itemId($ownerId, $itemCode);
        $item = $this->visibleItem($owners, $itemId);
        $context = $this->reads->item(self::itemOf($item));
        $isBlock = $source->type !== LocationType::Blocked;
        $standard = $isBlock || $context->assignment === null
            ? null
            : $this->locationById($context->assignment->locationId);
        $rows = array_values(array_filter(
            $this->queries->stockAt($owners, $source->id),
            static fn (array $row): bool => $row['item_id'] === $itemId,
        ));

        return self::pick(self::ITEM, $item) + [
            'type' => ($isBlock ? TaskType::Block : TaskType::Unblock)->value,
            'source' => $source->barcode,
            'stock' => array_map(
                static fn (array $row): array
                    => self::pick(['stock_status', 'quantity', 'reserved_quantity', 'free_quantity'], $row),
                $rows,
            ),
            'target' => $standard?->barcode,
            'locations' => match (true) {
                $isBlock => $this->usable->for($context->item, LocationType::Blocked),
                $standard === null => $this->usable->for($context->item, LocationType::NewPart),
                default => [],
            },
            'obstacle' => Obstacle::of(function () use ($context, $source, $standard, $isBlock, $rows): void {
                if ($isBlock) {
                    $this->rules->assertBlockSource($context, $source);
                } else {
                    $this->rules->assertUnblockSource($context, $source);
                }
                if ($standard !== null) {
                    $this->rules->assertPutawayTarget($context, $standard);
                }
                if (!array_any($rows, static fn (array $row): bool => $row['free_quantity'] > 0)) {
                    throw StockRules::insufficient($source, 0, 1);
                }
            }),
        ];
    }

    // ---------------------------------------------------------------- Akadályok

    /** Az igazolás akadálya, a célhelyet helyesnek véve. @param array<string, mixed> $task @return array<string, mixed>|null */
    private function confirmationObstacle(array $task): ?array
    {
        $context = $this->reads->item(self::itemOf($task));
        $source = $this->locationById($task['source_location_id']);
        $target = $this->locationById($task['target_location_id']);

        return Obstacle::of(fn () => $task['type'] === TaskType::Block->value
            ? $this->rules->assertBlockConfirmable($context, $source, $target)
            : $this->rules->assertUnblockConfirmable($context, $source, $target));
    }

    /** @param array<string, mixed> $report @return array<string, mixed>|null */
    private function resolutionObstacle(array $report): ?array
    {
        $context = $this->reads->item(self::itemOf($report));
        $standard = $this->locationById($report['standard_location_id']);

        return Obstacle::of(fn () => $this->rules->assertTransferCanStart($context, $standard, $this->picking));
    }

    /** Az áthelyezés indításának akadálya, az új hely nélkül. @param array<string, mixed> $item @return array<string, mixed>|null */
    private function transferObstacle(array $item, Location $source): ?array
    {
        $context = $this->reads->item(self::itemOf($item));
        $row = $this->stock->findByKey($item['owner_id'], $item['item_id'], $source->id, StockStatus::Available);

        return Obstacle::of(function () use ($context, $source, $row): void {
            $this->rules->assertMovable($context);
            $this->rules->assertTransferCanStart($context, $source, $this->picking);
            if ($row === null || $row->quantity === 0) {
                throw StockRules::insufficient($source, 0, 1);
            }
        });
    }

    /**
     * A kijelölés akadálya. Több helynél elég, ha az egyikről kijelölhető; különben az első hely akadálya.
     *
     * @param list<array<string, mixed>> $rows a StockQueryRepository::newPartStock() sorai
     * @return array<string, mixed>|null
     */
    private function assignmentObstacle(ItemContext $context, array $rows): ?array
    {
        if ($context->assignment !== null) {
            return null;
        }
        $first = null;
        foreach ($rows as $row) {
            $source = Location::fromRow(['id' => $row['location_id']] + $row);
            $stock = StockRow::fromRow([
                'id' => $row['stock_id'],
                'stock_status' => StockStatus::Available->value,
            ] + $row);
            $obstacle = Obstacle::of(function () use ($context, $source, $stock): void {
                $this->rules->assertAssignmentSource($context, $source);
                $this->rules->assertUnreservedStock($context, $stock, $source);
            });
            if ($obstacle === null) {
                return null;
            }
            $first ??= $obstacle;
        }

        return $first ?? Obstacle::of(static fn () => throw new ConflictException(
            ErrorCode::InsufficientStock,
            'A cikkből nincs betárolható áru új cikk helyen.',
            ['free' => 0],
        ));
    }

    // ---------------------------------------------------------------- Láthatóság és alak

    /** A listák tulajdonosi szűrője. @return list<int>|null NULL: mindegyik */
    private static function owners(Actor $actor): ?array
    {
        $actor->requireAny(Permission::StockView, Permission::StockViewAll);

        return $actor->visibleOwnerIds();
    }

    /** @param list<int>|null $owners @return array<string, mixed> */
    private function visibleItem(?array $owners, int $itemId): array
    {
        return $this->queries->item($owners, $itemId)
            ?? throw new NotFoundException(ErrorCode::ItemNotFound, 'A cikk nem található.');
    }

    private function locationById(int $id): Location
    {
        return $this->locations->find($id) ?? throw new LogicException("A(z) {$id} tárhely nem létezik.");
    }

    /** @param array<string, mixed> $row */
    private static function itemOf(array $row): Item
    {
        return Item::fromRow([
            'id' => $row['item_id'],
            'name' => $row['item_name'],
            'barcode' => null,
            'status' => $row['item_status'],
        ] + $row);
    }

    /**
     * @param array<string, mixed> $item
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    private function newPartOf(array $item, array $rows, ItemContext $context, ?string $standard): array
    {
        return self::pick(self::ITEM, $item) + [
            'dimensions' => self::dimensionsOf($item),
            'locations' => array_map(static fn (array $row): array => self::pick(['barcode', 'quantity'], $row), $rows),
            'standard_location' => $standard,
            'obstacle' => $this->assignmentObstacle($context, $rows),
        ];
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private static function reportOf(array $row): array
    {
        return self::pick(['id', 'status', ...self::ITEM, 'quantity', 'package_id', 'package_number',
            'standard_location', 'reported_by', 'reported_at'], $row);
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private static function transferOf(array $row): array
    {
        return self::pick(['id', 'status', ...self::ITEM, 'quantity', 'no_fit_report_id', 'package_id', 'package_number',
            'source', 'target', 'previous_target', 'executor_id', 'executor_name', 'started_by', 'created_at'], $row);
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private static function blockingOf(array $row): array
    {
        return self::pick(['id', 'type', 'status', ...self::ITEM, 'quantity', 'source', 'target', 'source_status',
            'target_status', 'started_by', 'created_at'], $row);
    }

    /** @param array<string, mixed> $row @return array<string, int>|null */
    private static function dimensionsOf(array $row): ?array
    {
        return $row['length_mm'] === null ? null : self::pick(self::DIMENSIONS, $row);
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
