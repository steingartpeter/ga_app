<?php

declare(strict_types=1);

namespace App\Domain\Stock;

use App\Core\RetryTransaction;
use App\Domain\Item\ItemRepository;
use App\Domain\Item\ItemStatus;
use App\Domain\Location\Location;
use App\Domain\Location\LocationAssignmentRepository;
use App\Domain\Location\LocationRepository;
use App\Domain\Location\LocationType;
use App\Domain\Shared\AuditLog;
use App\Domain\Shared\ConflictException;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Input;
use App\Domain\Shared\NotFoundException;
use App\Domain\Shared\RequestExecutor;
use App\Domain\Shared\RequestId;
use App\Domain\Shared\ValidationException;
use App\Domain\Stock\Gateway\InboundGateway;
use App\Domain\Stock\Gateway\OrderGateway;
use App\Domain\Stock\Gateway\PackageReceipt;
use App\Domain\Stock\Gateway\PickingGateway;
use App\Domain\Tenant\OwnerRepository;
use App\Domain\User\Actor;
use App\Domain\User\Permission;
use LogicException;
use PDOException;

/**
 * A stock tábla egyetlen írója (docs/spec-01-alapmodulok.md).
 *
 * Minden művelet egy tranzakció: a készlet, a napló, a feladat és a kérés eredménye együtt
 * véglegesül. A zárolás előtti olvasás csak a zárolandó sorokat jelöli ki; ha közben
 * elavult, a tranzakció elölről indul.
 *
 * Az ismételt request_id kezelését a RequestExecutor végzi.
 */
final readonly class StockMovementService
{
    private const string REASON_NO_FIT = 'NO_FIT';
    private const string REASON_TRANSFER_CANCELLED = 'TRANSFER_CANCELLED';
    private const string REASON_RECEIPT_ERROR = 'RECEIPT_ERROR';

    public function __construct(
        private RequestExecutor $requests,
        private StockLocks $locks,
        private StockRules $rules,
        private StockLedger $ledger,
        private ItemClosureCheck $closureCheck,
        private StockRepository $stock,
        private TransferTaskRepository $tasks,
        private NoFitReportRepository $reports,
        private CountRequestRepository $countRequests,
        private LocationRepository $locations,
        private LocationAssignmentRepository $assignments,
        private ItemRepository $items,
        private OwnerRepository $owners,
        private AuditLog $audit,
        private PickingGateway $picking,
        private OrderGateway $orders,
        private InboundGateway $inbound,
    ) {
    }

    // ---------------------------------------------------------------- Átvétel és betárolás

    /**
     * Egy cikk készletre vétele a kolliból RECEIVING helyre. A tulajdonost a kolli, az eredetet (avizált vagy sem) a
     * tételei adják; a kérésből egyik sem jöhet.
     *
     * Kivezetett cikk, valamint kifutó cikk avizó nélkül AVAILABLE helyett ON_HOLD állapotot kap;
     * a könyvelt állapot az eredményben olvasható.
     *
     * @param bool $surplusConfirmed a dolgozó megerősítette, hogy a vártnál több áru érkezett
     */
    public function receive(
        Actor $actor,
        RequestId $requestId,
        int $packageId,
        string $itemCode,
        string $receivingBarcode,
        int $quantity,
        StockStatus $status = StockStatus::Available,
        bool $surplusConfirmed = false,
    ): OperationResult {
        $actor->requireAny(Permission::ReceiptConfirm);
        $itemCode = Input::text($itemCode, 'Cikk');
        $receivingBarcode = Input::text($receivingBarcode, 'Átvételi hely');
        Input::assertQuantity($quantity);
        if ($status === StockStatus::OnHold) {
            throw new ValidationException(
                ErrorCode::InvalidInput,
                'Átvételkor az áru ép vagy sérült lehet; a visszatartást a rendszer állapítja meg.',
            );
        }
        $payload = [$packageId, $itemCode, $receivingBarcode, $quantity, $status->value, $surplusConfirmed];

        return $this->execute($actor, $requestId, 'receive', $payload, function (int $request) use (
            $actor,
            $packageId,
            $itemCode,
            $receivingBarcode,
            $quantity,
            $status,
            $surplusConfirmed,
        ): OperationResult {
            $ownerId = $this->inbound->packageOwner($packageId);
            if ($ownerId === null || !$actor->canSeeOwner($ownerId)) {
                throw new NotFoundException(ErrorCode::PackageNotFound, 'A kolli nem található.');
            }
            $itemId = $this->packageItemId($ownerId, $packageId, $itemCode);
            $seen = $this->locationByBarcode($actor, $receivingBarcode);

            $location = $this->locks->locations([$seen->id])[$seen->id];
            $this->locks->stock($ownerId, [$itemId], [$location->id]);
            $context = $this->locks->items($ownerId, [$itemId])[$itemId];
            $this->assertOwnerActive($ownerId);
            $this->rules->assertSharedTarget($location, LocationType::Receiving, $ownerId);
            $advised = $this->inbound->lockForReceipt($packageId, $itemId, $quantity, $surplusConfirmed);

            $unexpected = $context->item->status === ItemStatus::Discontinued
                || ($context->item->status === ItemStatus::PhasingOut && !$advised);
            if ($unexpected && $status === StockStatus::Available) {
                $status = StockStatus::OnHold;
            }
            $operationId = $this->ledger->receive(
                new Booking($request, $actor, MovementType::Receipt, $quantity, new MovementNote(
                    self::packageReference($packageId),
                )),
                $ownerId,
                $itemId,
                $location,
                $status,
            );

            return new OperationResult(
                $ownerId,
                $itemId,
                $quantity,
                $location->id,
                operationId: $operationId,
                stockStatus: $status,
                receiptId: $this->inbound->recordReceipt($packageId, $itemId, $operationId, $quantity, $status),
            );
        });
    }

    /**
     * Téves átvétel javítása kisebb mennyiségre (spec-02, 3.7): RECEIPT a valós, majd REVERSAL a teljes eredeti
     * mennyiséggel. Ez a sorrend a részben már betárolt átvételnél is elvégezhető, mert a helyen csak a különbségnek
     * kell meglennie. Ha az sincs ott, könyvelés nélkül leltárkérés készül arra a helyre, ahová az áru került.
     *
     * @param string|null $countBarcode a leltározandó hely; NULL esetén a cikk standard helye
     */
    public function correctReceipt(
        Actor $actor,
        RequestId $requestId,
        int $receiptId,
        int $actualQuantity,
        string $reason,
        ?string $countBarcode = null,
    ): OperationResult {
        $actor->requireAny(Permission::InboundResolve);
        $reason = Input::text($reason, 'Javítás indoka', 500);
        $countBarcode = $countBarcode === null ? null : Input::text($countBarcode, 'Leltározandó hely');
        if ($actualQuantity !== 0) {
            Input::assertQuantity($actualQuantity);
        }
        $payload = [$receiptId, $actualQuantity, $reason, $countBarcode];

        return $this->execute($actor, $requestId, 'correct_receipt', $payload, function (int $request) use (
            $actor,
            $receiptId,
            $actualQuantity,
            $reason,
            $countBarcode,
        ): OperationResult {
            $seen = $this->inbound->findReceipt($receiptId);
            if ($seen === null || !$actor->canSeeOwner($seen->ownerId)) {
                throw new NotFoundException(ErrorCode::ReceiptNotFound, 'Az átvétel nem található.');
            }
            [$ownerId, $itemId] = [$seen->ownerId, $seen->itemId];
            $standardId = $this->assignments->findForItem($ownerId, $itemId)?->locationId;
            $countId = $countBarcode === null ? null : $this->locationByBarcode($actor, $countBarcode)->id;
            // Standard helyen csak ép áru állhat, ezért a sérült vagy visszatartott áru helyét meg kell adni.
            if ($countId === null && $seen->status === StockStatus::Available) {
                $countId = $standardId;
            }

            $locked = $this->locks->locations($countId === null ? [$seen->locationId] : [$seen->locationId, $countId]);
            $location = $locked[$seen->locationId];
            $this->locks->stock($ownerId, [$itemId], [$location->id]);
            $context = $this->locks->items($ownerId, [$itemId])[$itemId];
            if ($context->assignment?->locationId !== $standardId) {
                throw new RetryTransaction('A cikk tárhelye időközben megváltozott.');
            }
            $this->assertOwnerActive($ownerId);
            $receipt = $this->inbound->lockForCorrection($receiptId);
            if ($actualQuantity >= $receipt->quantity) {
                throw new ValidationException(
                    ErrorCode::InvalidInput,
                    "Az átvétel {$receipt->quantity} darabos, a javítás csak ennél kisebb mennyiségre szólhat. "
                    . 'A többletet kiegészítő átvétellel kell könyvelni.',
                );
            }
            $this->rules->assertMovable($context);

            $row = $this->stock->lockByKey($ownerId, $itemId, $location->id, $receipt->status);
            if ($row === null || $row->free() < $receipt->quantity - $actualQuantity) {
                return $this->requestReceiptCount(
                    $actor,
                    $receipt,
                    $actualQuantity,
                    $reason,
                    $countId === null ? null : $locked[$countId],
                );
            }
            $this->rules->assertSource($location);

            $note = static fn (?int $reverses): MovementNote => new MovementNote(
                self::packageReference($receipt->packageId),
                self::REASON_RECEIPT_ERROR,
                $reason,
                $reverses,
            );
            $operationId = $actualQuantity === 0 ? null : $this->ledger->receive(
                new Booking($request, $actor, MovementType::Receipt, $actualQuantity, $note(null)),
                $ownerId,
                $itemId,
                $location,
                $receipt->status,
            );
            $reversalId = $this->ledger->remove(
                new Booking(
                    $request,
                    $actor,
                    MovementType::Reversal,
                    $receipt->quantity,
                    $note($receipt->operationId),
                ),
                $row,
            );

            return new OperationResult(
                $ownerId,
                $itemId,
                $actualQuantity,
                $location->id,
                operationId: $operationId,
                stockStatus: $receipt->status,
                receiptId: $this->inbound->recordCorrection(
                    $receipt,
                    $actor->userId,
                    $reason,
                    $reversalId,
                    $operationId,
                    $actualQuantity,
                ),
                reversalOperationId: $reversalId,
            );
        });
    }

    /**
     * Betárolás igazolása, részmennyiségre is. A cikk csak a standard helyére kerülhet; ha még nincs
     * ilyen, RECEIVING helyről NEW_PART helyre megy, összerendelés nélkül. A kijelölés után a más
     * NEW_PART helyen maradt áru is ezzel jut a standard helyre.
     */
    public function putAway(
        Actor $actor,
        RequestId $requestId,
        string $sourceBarcode,
        string $itemCode,
        int $quantity,
        string $targetBarcode,
    ): OperationResult {
        $actor->requireAny(Permission::PutawayConfirm);
        $sourceBarcode = Input::text($sourceBarcode, 'Kiinduló hely');
        $itemCode = Input::text($itemCode, 'Cikk');
        $targetBarcode = Input::text($targetBarcode, 'Célhely');
        Input::assertQuantity($quantity);
        $payload = [$sourceBarcode, $itemCode, $quantity, $targetBarcode];

        return $this->execute($actor, $requestId, 'put_away', $payload, function (int $request) use (
            $actor,
            $sourceBarcode,
            $itemCode,
            $quantity,
            $targetBarcode,
        ): OperationResult {
            [$seen, $ownerId] = $this->scannedSource(
                $actor,
                $sourceBarcode,
                LocationType::Receiving,
                LocationType::NewPart,
            );
            $itemId = $this->itemIdByCode($ownerId, $itemCode);
            $seenTarget = $this->locationByBarcode($actor, $targetBarcode);

            $locked = $this->locks->locations([$seen->id, $seenTarget->id]);
            $source = self::unchangedOwner($locked[$seen->id], $ownerId);
            $target = $locked[$seenTarget->id];
            $this->locks->stock($ownerId, [$itemId], array_keys($locked));
            $context = $this->locks->items($ownerId, [$itemId])[$itemId];

            $this->rules->assertMovable($context);
            $this->rules->assertSource($source);
            if ($context->item->status === ItemStatus::Discontinued) {
                throw self::itemStatusNotAllowed($context, 'nem tárolható be');
            }
            if ($context->assignment === null && $source->type === LocationType::NewPart) {
                throw new ConflictException(
                    ErrorCode::ItemHasNoLocation,
                    'A cikknek még nincs standard tárhelye, előbb a trouble shooternek kell kijelölnie.',
                );
            }
            $this->assertPutawayTarget($context, $target);
            $from = $this->rules->assertFreeQuantity(
                $this->stock->lockByKey($ownerId, $itemId, $source->id, StockStatus::Available),
                $quantity,
                $source,
            );

            $operationId = $this->ledger->move(
                new Booking($request, $actor, MovementType::Putaway, $quantity),
                $from,
                $target,
                StockStatus::Available,
            );

            return new OperationResult($ownerId, $itemId, $quantity, $target->id, operationId: $operationId);
        });
    }

    /**
     * Trouble shooter: új cikk standard helyének kijelölése a szabad hely szkennelésével (spec 3.8). A
     * NEW_PART helyen álló teljes mennyiség átkerül, és ugyanabban a tranzakcióban létrejön az összerendelés.
     */
    public function assignStandardLocation(
        Actor $actor,
        RequestId $requestId,
        string $newPartBarcode,
        string $itemCode,
        string $targetBarcode,
    ): OperationResult {
        $actor->requireAny(Permission::AssignmentCreate);
        $newPartBarcode = Input::text($newPartBarcode, 'Új cikk helye');
        $itemCode = Input::text($itemCode, 'Cikk');
        $targetBarcode = Input::text($targetBarcode, 'Standard hely');
        $payload = [$newPartBarcode, $itemCode, $targetBarcode];

        return $this->execute($actor, $requestId, 'assign_standard_location', $payload, function (int $request) use (
            $actor,
            $requestId,
            $newPartBarcode,
            $itemCode,
            $targetBarcode,
        ): OperationResult {
            [$seen, $ownerId] = $this->scannedSource($actor, $newPartBarcode, LocationType::NewPart);
            $itemId = $this->itemIdByCode($ownerId, $itemCode);
            $seenTarget = $this->locationByBarcode($actor, $targetBarcode);

            $locked = $this->locks->locations([$seen->id, $seenTarget->id]);
            $target = $locked[$seenTarget->id];
            $this->locks->stock($ownerId, [$itemId], [$seen->id]);
            $context = $this->locks->items($ownerId, [$itemId])[$itemId];

            // A forráshely ellenőrzése előtt: a közben nyertes kijelölés ki is üríthette azt.
            if ($context->assignment !== null) {
                $barcode = $this->locations->find($context->assignment->locationId)?->barcode;
                throw new ConflictException(
                    ErrorCode::ItemHasLocation,
                    "A cikknek már van standard tárhelye. A cikk helye: {$barcode}.",
                    ['expected_location' => $barcode],
                );
            }
            $source = self::unchangedOwner($locked[$seen->id], $ownerId);
            $this->rules->assertMovable($context);
            $this->rules->assertSource($source);
            if ($context->item->status === ItemStatus::Discontinued) {
                throw self::itemStatusNotAllowed($context, 'standard tárhely nem jelölhető ki');
            }
            if ($context->item->dimensions === null) {
                throw new ConflictException(
                    ErrorCode::ItemHasNoDimensions,
                    'A standard tárhely kijelölése előtt rögzíteni kell a cikk méreteit és súlyát.',
                );
            }
            $this->rules->assertFreeStorage($target, $ownerId);
            $row = $this->rules->assertFreeQuantity(
                $this->stock->lockByKey($ownerId, $itemId, $source->id, StockStatus::Available),
                1,
                $source,
            );
            if ($row->reservedQuantity > 0) {
                throw self::openTaskOnLocation($source, array_keys(array_filter(
                    $context->openTasks,
                    static fn (TransferTask $task): bool => $task->sourceLocationId === $source->id,
                )));
            }

            $this->locations->claim($target->id, $ownerId);
            $assignmentId = $this->assignments->add($ownerId, $itemId, $target->id, $actor->userId);
            $operationId = $this->ledger->move(
                new Booking($request, $actor, MovementType::Putaway, $row->quantity),
                $row,
                $target,
                StockStatus::Available,
            );
            $this->audit->record(
                $actor,
                $ownerId,
                'assignment.create',
                'location_assignment',
                $assignmentId,
                $requestId,
                new: ['item_id' => $itemId, 'location_id' => $target->id],
            );

            return new OperationResult($ownerId, $itemId, $row->quantity, $target->id, operationId: $operationId);
        });
    }

    // ---------------------------------------------------------------- „Nem fér el” jelzés

    /** A dolgozó jelzése, könyvelés nélkül. A lezárásáig a cikk minden további mozgása szünetel. */
    public function reportNoFit(
        Actor $actor,
        RequestId $requestId,
        string $receivingBarcode,
        string $itemCode,
        int $quantity,
    ): OperationResult {
        $actor->requireAny(Permission::PutawayReport);
        $receivingBarcode = Input::text($receivingBarcode, 'Átvételi hely');
        $itemCode = Input::text($itemCode, 'Cikk');
        Input::assertQuantity($quantity);
        $payload = [$receivingBarcode, $itemCode, $quantity];

        return $this->execute($actor, $requestId, 'report_no_fit', $payload, function () use (
            $actor,
            $receivingBarcode,
            $itemCode,
            $quantity,
        ): OperationResult {
            [$seen, $ownerId] = $this->scannedSource($actor, $receivingBarcode, LocationType::Receiving);
            $itemId = $this->itemIdByCode($ownerId, $itemCode);
            $standardId = $this->assignedLocationId($ownerId, $itemId);

            $locked = $this->locks->locations([$seen->id, $standardId]);
            $source = self::unchangedOwner($locked[$seen->id], $ownerId);
            $this->locks->stock($ownerId, [$itemId], [$source->id]);
            $context = $this->locks->items($ownerId, [$itemId])[$itemId];

            self::assertAssignmentUnchanged($context, $standardId);
            $this->rules->assertMovable($context);
            $this->rules->assertFreeQuantity(
                $this->stock->lockByKey($ownerId, $itemId, $source->id, StockStatus::Available),
                $quantity,
                $source,
            );
            $reportId = $this->reports->add($ownerId, $itemId, $source->id, $standardId, $quantity, $actor->userId);

            return new OperationResult($ownerId, $itemId, $quantity, $standardId, reportId: $reportId);
        });
    }

    /** A jelzés visszavonása, ha az áru mégis elfér. */
    public function cancelNoFitReport(Actor $actor, RequestId $requestId, int $reportId): OperationResult
    {
        $actor->requireAny(Permission::PutawayReport, Permission::PutawayResolve);

        return $this->execute($actor, $requestId, 'cancel_no_fit_report', [$reportId], function () use (
            $actor,
            $requestId,
            $reportId,
        ): OperationResult {
            $seen = $this->visibleReport($actor, $reportId);
            $this->locks->locations([$seen->receivingLocationId, $seen->standardLocationId]);
            $this->lockOpenReport($seen);

            $this->reports->close($reportId, NoFitReportStatus::Cancelled, $actor->userId);
            $this->audit->record(
                $actor,
                $seen->ownerId,
                'no_fit_report.cancel',
                'no_fit_report',
                $reportId,
                $requestId,
                ['status' => NoFitReportStatus::Open->value],
                ['status' => NoFitReportStatus::Cancelled->value],
            );

            return new OperationResult($seen->ownerId, $seen->itemId, $seen->quantity, reportId: $reportId);
        });
    }

    /**
     * Trouble shooter: a fizikailag lehetetlen betárolás igazolása és a teljes készlet áthelyezésének
     * indítása egyetlen tranzakcióban.
     */
    public function resolveNoFit(
        Actor $actor,
        RequestId $requestId,
        int $reportId,
        string $targetBarcode,
    ): OperationResult {
        $actor->requireAny(Permission::PutawayResolve);
        $actor->requireAny(Permission::TransferStart);
        $targetBarcode = Input::text($targetBarcode, 'Célhely');

        return $this->execute($actor, $requestId, 'resolve_no_fit', [$reportId, $targetBarcode], function (
            int $request,
        ) use (
            $actor,
            $reportId,
            $targetBarcode,
        ): OperationResult {
            $seen = $this->visibleReport($actor, $reportId);
            $seenTarget = $this->locationByBarcode($actor, $targetBarcode);
            $ownerId = $seen->ownerId;
            $itemId = $seen->itemId;

            $locked = $this->locks->locations([
                $seen->receivingLocationId,
                $seen->standardLocationId,
                $seenTarget->id,
            ]);
            $receiving = $locked[$seen->receivingLocationId];
            $standard = $locked[$seen->standardLocationId];
            $target = $locked[$seenTarget->id];
            $this->locks->stock($ownerId, [$itemId], [$receiving->id, $standard->id]);
            $context = $this->lockOpenReport($seen);
            $report = $context->openReport ?? throw new LogicException('A nyitott jelzés hiányzik.');

            if ($context->assignment?->locationId !== $standard->id) {
                throw new LogicException("A(z) {$reportId} jelzés standard helye nem a cikk helye.");
            }
            $this->rules->assertSource($receiving);
            $this->rules->assertTarget($standard, LocationType::Storage, $ownerId);
            $this->assertTransferCanStart($context, $standard);
            $this->rules->assertFreeStorage($target, $ownerId);

            $from = $this->rules->assertFreeQuantity(
                $this->stock->lockByKey($ownerId, $itemId, $receiving->id, StockStatus::Available),
                $report->quantity,
                $receiving,
            );
            $putawayId = $this->ledger->move(
                new Booking($request, $actor, MovementType::Putaway, $report->quantity, new MovementNote(
                    new Reference('NO_FIT_REPORT', $report->id),
                    self::REASON_NO_FIT,
                )),
                $from,
                $standard,
                StockStatus::Available,
            );
            $this->reports->close($report->id, NoFitReportStatus::Resolved, $actor->userId);

            $complete = $this->stock->lockByKey($ownerId, $itemId, $standard->id, StockStatus::Available)
                ?? throw new LogicException('A betárolt készletsor hiányzik.');
            $taskId = $this->tasks->add(
                TaskType::Full,
                $ownerId,
                $itemId,
                $standard->id,
                $target->id,
                StockStatus::Available,
                StockStatus::Available,
                $complete->quantity,
                $actor->userId,
                $report,
                $putawayId,
            );

            return new OperationResult(
                $ownerId,
                $itemId,
                $complete->quantity,
                $target->id,
                $putawayId,
                $taskId,
                TaskStatus::Pending,
                $report->id,
            );
        });
    }

    // ---------------------------------------------------------------- Kétlépéses áthelyezés

    /** A cikk teljes készletének áthelyezése másik standard helyre. A készlet az igazolásig nem változik. */
    public function startTransfer(
        Actor $actor,
        RequestId $requestId,
        int $itemId,
        string $targetBarcode,
    ): OperationResult {
        $actor->requireAny(Permission::TransferStart);
        $targetBarcode = Input::text($targetBarcode, 'Célhely');

        return $this->execute($actor, $requestId, 'start_transfer', [$itemId, $targetBarcode], function () use (
            $actor,
            $itemId,
            $targetBarcode,
        ): OperationResult {
            $ownerId = $this->assertItemVisible($actor, $itemId);
            $sourceId = $this->assignedLocationId($ownerId, $itemId);
            $seenTarget = $this->locationByBarcode($actor, $targetBarcode);

            $locked = $this->locks->locations([$sourceId, $seenTarget->id]);
            $source = $locked[$sourceId];
            $target = $locked[$seenTarget->id];
            $this->locks->stock($ownerId, [$itemId], [$sourceId]);
            $context = $this->locks->items($ownerId, [$itemId])[$itemId];

            self::assertAssignmentUnchanged($context, $sourceId);
            $this->rules->assertMovable($context);
            $this->rules->assertSource($source, lockedAllowed: true);
            $this->assertTransferCanStart($context, $source);
            $this->rules->assertFreeStorage($target, $ownerId);
            $row = $this->stock->lockByKey($ownerId, $itemId, $sourceId, StockStatus::Available);
            if ($row === null || $row->quantity === 0) {
                throw StockRules::insufficient($source, 0, 1);
            }

            $taskId = $this->tasks->add(
                TaskType::Full,
                $ownerId,
                $itemId,
                $sourceId,
                $target->id,
                StockStatus::Available,
                StockStatus::Available,
                $row->quantity,
                $actor->userId,
            );

            return new OperationResult(
                $ownerId,
                $itemId,
                $row->quantity,
                $target->id,
                taskId: $taskId,
                taskStatus: TaskStatus::Pending,
            );
        });
    }

    /** A dolgozó felveszi a feladatot a forráshely szkennelésével; megkezdett feladatot másik dolgozó átvehet. */
    public function pickUpTransfer(
        Actor $actor,
        RequestId $requestId,
        int $taskId,
        string $sourceBarcode,
    ): OperationResult {
        $actor->requireAny(Permission::TransferConfirm);
        $sourceBarcode = Input::text($sourceBarcode, 'Forráshely');

        return $this->execute($actor, $requestId, 'pick_up_transfer', [$taskId, $sourceBarcode], function () use (
            $actor,
            $requestId,
            $taskId,
            $sourceBarcode,
        ): OperationResult {
            [$task, $locked] = $this->lockOpenTask($actor, $taskId, [TaskType::Full]);
            $this->rules->assertScanned($locked[$task->sourceLocationId], $sourceBarcode);

            $this->tasks->pickUp($taskId, $actor->userId);
            if ($task->executorId !== null && $task->executorId !== $actor->userId) {
                $this->audit->record(
                    $actor,
                    $task->ownerId,
                    'transfer.take_over',
                    'transfer_task',
                    $taskId,
                    $requestId,
                    ['executor_id' => $task->executorId],
                    ['executor_id' => $actor->userId],
                );
            }

            return self::taskResult($task, TaskStatus::InProgress, $task->targetLocationId);
        });
    }

    /**
     * Új célhely ugyanazon a feladaton. Megkezdett feladatnál a régi célhely lefoglalva marad, amíg a
     * dolgozó nem igazolja, hogy üres.
     */
    public function changeTransferTarget(
        Actor $actor,
        RequestId $requestId,
        int $taskId,
        string $newTargetBarcode,
    ): OperationResult {
        $actor->requireAny(Permission::TransferManage);
        $newTargetBarcode = Input::text($newTargetBarcode, 'Új célhely');

        return $this->execute($actor, $requestId, 'change_transfer_target', [$taskId, $newTargetBarcode], function () use (
            $actor,
            $requestId,
            $taskId,
            $newTargetBarcode,
        ): OperationResult {
            $newTargetId = $this->locationByBarcode($actor, $newTargetBarcode)->id;
            [$task, $locked] = $this->lockOpenTask($actor, $taskId, [TaskType::Full], [$newTargetId]);
            $this->assertPreviousTargetConfirmed($task, $locked);
            $this->rules->assertFreeStorage($locked[$newTargetId], $task->ownerId);

            $previousId = $task->status === TaskStatus::InProgress ? $task->targetLocationId : null;
            $this->tasks->changeTarget($taskId, $newTargetId, $previousId);
            $this->audit->record(
                $actor,
                $task->ownerId,
                'transfer.change_target',
                'transfer_task',
                $taskId,
                $requestId,
                ['target_location_id' => $task->targetLocationId],
                ['target_location_id' => $newTargetId],
            );

            return self::taskResult($task, $task->status, $newTargetId);
        });
    }

    /** A dolgozó igazolja, hogy a lecserélt célhely üres; ezzel a hely felszabadul. */
    public function confirmPreviousTargetEmpty(
        Actor $actor,
        RequestId $requestId,
        int $taskId,
        string $previousTargetBarcode,
    ): OperationResult {
        $actor->requireAny(Permission::TransferConfirm);
        $previousTargetBarcode = Input::text($previousTargetBarcode, 'Korábbi célhely');
        $payload = [$taskId, $previousTargetBarcode];

        return $this->execute($actor, $requestId, 'confirm_previous_target_empty', $payload, function () use (
            $actor,
            $requestId,
            $taskId,
            $previousTargetBarcode,
        ): OperationResult {
            [$task, $locked] = $this->lockOpenTask($actor, $taskId, [TaskType::Full]);
            $previousId = $task->previousTargetLocationId;
            if ($previousId === null) {
                throw new ConflictException(
                    ErrorCode::NoPreviousTarget,
                    'A feladatnak nincs ellenőrzésre váró korábbi célhelye.',
                );
            }
            $this->rules->assertScanned($locked[$previousId], $previousTargetBarcode);

            $this->tasks->clearPreviousTarget($taskId);
            $this->audit->record(
                $actor,
                $task->ownerId,
                'transfer.previous_target_empty',
                'transfer_task',
                $taskId,
                $requestId,
                ['previous_target_location_id' => $previousId],
            );

            return self::taskResult($task, $task->status, $task->targetLocationId);
        });
    }

    /**
     * Az áthelyezés célhelyi igazolása: a készlet, a foglalás és az összerendelés egyszerre vált át.
     *
     * @param bool $sourceEmpty a forráshely (kivételes betárolásnál az átvételi hely is) kiürült
     * @param int|null $foundQuantity eltérő talált darabszám; a könyvelés a teljes mennyiség marad, és
     *                                leltárkérés készül
     */
    public function confirmTransfer(
        Actor $actor,
        RequestId $requestId,
        int $taskId,
        string $sourceBarcode,
        string $itemCode,
        string $targetBarcode,
        bool $sourceEmpty,
        ?int $foundQuantity = null,
    ): OperationResult {
        $actor->requireAny(Permission::TransferConfirm);
        $sourceBarcode = Input::text($sourceBarcode, 'Forráshely');
        $itemCode = Input::text($itemCode, 'Cikk');
        $targetBarcode = Input::text($targetBarcode, 'Célhely');
        if ($foundQuantity !== null && $foundQuantity !== 0) {
            Input::assertQuantity($foundQuantity);
        }
        $payload = [$taskId, $sourceBarcode, $itemCode, $targetBarcode, $sourceEmpty, $foundQuantity];

        return $this->execute($actor, $requestId, 'confirm_transfer', $payload, function (int $request) use (
            $actor,
            $taskId,
            $sourceBarcode,
            $itemCode,
            $targetBarcode,
            $sourceEmpty,
            $foundQuantity,
        ): OperationResult {
            [$task, $locked, $context] = $this->lockOpenTask($actor, $taskId, [TaskType::Full]);
            $source = $locked[$task->sourceLocationId];
            $target = $locked[$task->targetLocationId];

            if ($task->status !== TaskStatus::InProgress) {
                throw new ConflictException(
                    ErrorCode::TaskNotPickedUp,
                    'Az áthelyezést előbb fel kell venni a forráshely szkennelésével.',
                );
            }
            $this->rules->assertScanned($source, $sourceBarcode);
            if (!in_array($task->itemId, $this->items->idsByCode($task->ownerId, $itemCode), true)) {
                throw new ConflictException(ErrorCode::WrongItem, 'Nem ez az áthelyezendő cikk.');
            }
            $this->rules->assertScanned($target, $targetBarcode);
            $this->assertPreviousTargetConfirmed($task, $locked);
            if (!$sourceEmpty) {
                throw new ConflictException(
                    ErrorCode::SourceNotEmpty,
                    'Az áthelyezés csak akkor igazolható, ha minden felvételi hely kiürült.',
                );
            }
            $this->rules->assertNoOpenReport($context);
            $this->rules->assertSource($source, lockedAllowed: true);
            $this->rules->assertFreeStorage($target, $task->ownerId, $taskId);

            $row = $this->stock->lockByKey($task->ownerId, $task->itemId, $source->id, StockStatus::Available);
            $assignment = $context->assignment;
            if ($row?->quantity !== $task->quantity || $assignment?->locationId !== $source->id) {
                throw new LogicException("A(z) {$taskId} áthelyezés alatt megváltozott a forráshely.");
            }

            $this->locations->claim($target->id, $task->ownerId);
            $this->assignments->move($assignment->id, $target->id);
            $operationId = $this->ledger->move(
                new Booking($request, $actor, MovementType::Transfer, $task->quantity, self::taskNote($task)),
                $row,
                $target,
                StockStatus::Available,
                $row->reservedQuantity,
                $row->reservedQuantity,
            );
            $this->picking->redirectPendingPicks($task->ownerId, $task->itemId, $source->id, $target->id);

            $difference = $foundQuantity === $task->quantity ? null : $foundQuantity;
            $this->tasks->complete($taskId, $actor->userId, $difference);
            $countRequestId = $difference === null ? null : $this->countRequests->add(
                $task->ownerId,
                $target->id,
                $task->itemId,
                CountReason::TransferDifference,
                $taskId,
                $actor->userId,
            );

            return self::taskResult($task, TaskStatus::Completed, $target->id, $operationId, $countRequestId);
        });
    }

    /**
     * Áthelyezés lemondása. Megkezdett feladatnál a forráshely szkennelése igazolja a visszarakást.
     * Kivételes betárolásnál a betárolás visszakönyvelődik, és a jelzés újra nyitott lesz; ha már
     * megkezdték, az átvételi hely szkennelése is kell, mert az áru egy része oda kerül vissza.
     */
    public function cancelTransfer(
        Actor $actor,
        RequestId $requestId,
        int $taskId,
        ?string $sourceBarcode = null,
        ?string $receivingBarcode = null,
    ): OperationResult {
        $actor->requireAny(Permission::TransferManage);
        $sourceBarcode = $sourceBarcode === null ? null : Input::text($sourceBarcode, 'Forráshely');
        $receivingBarcode = $receivingBarcode === null ? null : Input::text($receivingBarcode, 'Átvételi hely');
        $payload = [$taskId, $sourceBarcode, $receivingBarcode];

        return $this->execute($actor, $requestId, 'cancel_transfer', $payload, function (
            int $request,
        ) use (
            $actor,
            $requestId,
            $taskId,
            $sourceBarcode,
            $receivingBarcode,
        ): OperationResult {
            [$task, $locked] = $this->lockOpenTask($actor, $taskId, [TaskType::Full]);
            $source = $locked[$task->sourceLocationId];
            if ($task->status === TaskStatus::InProgress) {
                $this->rules->assertScanned($source, $sourceBarcode ?? '');
                if ($task->outstandingLocationId !== null) {
                    $this->rules->assertScanned($locked[$task->outstandingLocationId], $receivingBarcode ?? '');
                }
                $this->assertPreviousTargetConfirmed($task, $locked);
            }

            $operationId = null;
            if ($task->noFitReportId !== null) {
                $operationId = $this->reversePutaway($request, $actor, $task, $source, $locked);
            }
            $this->tasks->cancel($taskId, $actor->userId);
            if ($task->noFitReportId !== null) {
                $this->reports->reopen($task->noFitReportId);
                $this->audit->record(
                    $actor,
                    $task->ownerId,
                    'no_fit_report.reopen',
                    'no_fit_report',
                    $task->noFitReportId,
                    $requestId,
                    ['status' => NoFitReportStatus::Resolved->value],
                    ['status' => NoFitReportStatus::Open->value],
                );
            }

            return self::taskResult($task, TaskStatus::Cancelled, $source->id, $operationId);
        });
    }

    // ---------------------------------------------------------------- Zárolás, feloldás, selejtezés

    /** Szabad mennyiség zárolásának indítása: a mennyiség lefoglalódik, a mozgás az igazoláskor könyvelődik. */
    public function startBlock(
        Actor $actor,
        RequestId $requestId,
        string $sourceBarcode,
        string $itemCode,
        StockStatus $sourceStatus,
        int $quantity,
        string $blockedBarcode,
        StockStatus $targetStatus,
    ): OperationResult {
        $actor->requireAny(Permission::StockBlock);
        $sourceBarcode = Input::text($sourceBarcode, 'Forráshely');
        $itemCode = Input::text($itemCode, 'Cikk');
        $blockedBarcode = Input::text($blockedBarcode, 'Zárolt áru helye');
        Input::assertQuantity($quantity);
        if ($targetStatus === StockStatus::Available) {
            throw new ValidationException(
                ErrorCode::InvalidInput,
                'A zárolt áru állapota csak sérült vagy visszatartott lehet.',
            );
        }
        $payload = [
            $sourceBarcode, $itemCode, $sourceStatus->value, $quantity, $blockedBarcode, $targetStatus->value,
        ];

        return $this->execute($actor, $requestId, 'start_block', $payload, function () use (
            $actor,
            $sourceBarcode,
            $itemCode,
            $sourceStatus,
            $quantity,
            $blockedBarcode,
            $targetStatus,
        ): OperationResult {
            [$seen, $ownerId] = $this->scannedSource(
                $actor,
                $sourceBarcode,
                LocationType::Storage,
                LocationType::Receiving,
                LocationType::NewPart,
            );
            $itemId = $this->itemIdByCode($ownerId, $itemCode);
            $seenTarget = $this->locationByBarcode($actor, $blockedBarcode);

            $locked = $this->locks->locations([$seen->id, $seenTarget->id]);
            $source = self::unchangedOwner($locked[$seen->id], $ownerId);
            $target = $locked[$seenTarget->id];
            $this->locks->stock($ownerId, [$itemId], [$source->id]);
            $context = $this->locks->items($ownerId, [$itemId])[$itemId];

            $this->rules->assertMovable($context);
            $this->rules->assertSource($source);
            $this->rules->assertSharedTarget($target, LocationType::Blocked, $ownerId);
            $row = $this->rules->assertFreeQuantity(
                $this->stock->lockByKey($ownerId, $itemId, $source->id, $sourceStatus),
                $quantity,
                $source,
            );

            return $this->startReservedTask($actor, TaskType::Block, $row, $target, $targetStatus, $quantity);
        });
    }

    /** Zárolás igazolása a BLOCKED helyen. */
    public function confirmBlock(
        Actor $actor,
        RequestId $requestId,
        int $taskId,
        string $blockedBarcode,
    ): OperationResult {
        $actor->requireAny(Permission::TransferConfirm, Permission::StockBlock);
        $blockedBarcode = Input::text($blockedBarcode, 'Zárolt áru helye');

        return $this->execute($actor, $requestId, 'confirm_block', [$taskId, $blockedBarcode], function (
            int $request,
        ) use (
            $actor,
            $taskId,
            $blockedBarcode,
        ): OperationResult {
            [$task, $locked, $context] = $this->lockOpenTask($actor, $taskId, [TaskType::Block]);
            $target = $locked[$task->targetLocationId];
            $this->rules->assertScanned($target, $blockedBarcode);
            $this->rules->assertMovable($context);
            $this->rules->assertSource($locked[$task->sourceLocationId]);
            $this->rules->assertSharedTarget($target, LocationType::Blocked, $task->ownerId);

            return $this->completeReservedTask($request, $actor, $task, $target, MovementType::Block);
        });
    }

    /**
     * Zárolt áru feloldásának indítása. A cél a cikk standard helye; csak összerendelés nélküli aktív
     * cikknél kell célhelyet megadni, amely NEW_PART típusú.
     */
    public function startUnblock(
        Actor $actor,
        RequestId $requestId,
        string $blockedBarcode,
        string $itemCode,
        StockStatus $sourceStatus,
        int $quantity,
        ?string $targetBarcode = null,
    ): OperationResult {
        $actor->requireAny(Permission::StockBlock);
        $blockedBarcode = Input::text($blockedBarcode, 'Zárolt áru helye');
        $itemCode = Input::text($itemCode, 'Cikk');
        $targetBarcode = $targetBarcode === null ? null : Input::text($targetBarcode, 'Célhely');
        Input::assertQuantity($quantity);
        $payload = [$blockedBarcode, $itemCode, $sourceStatus->value, $quantity, $targetBarcode];

        return $this->execute($actor, $requestId, 'start_unblock', $payload, function () use (
            $actor,
            $blockedBarcode,
            $itemCode,
            $sourceStatus,
            $quantity,
            $targetBarcode,
        ): OperationResult {
            [$seen, $ownerId] = $this->scannedSource($actor, $blockedBarcode, LocationType::Blocked);
            $itemId = $this->itemIdByCode($ownerId, $itemCode);
            $targetId = $targetBarcode === null
                ? $this->assignedLocationId($ownerId, $itemId)
                : $this->locationByBarcode($actor, $targetBarcode)->id;

            $locked = $this->locks->locations([$seen->id, $targetId]);
            $source = self::unchangedOwner($locked[$seen->id], $ownerId);
            $target = $locked[$targetId];
            $this->locks->stock($ownerId, [$itemId], [$source->id]);
            $context = $this->locks->items($ownerId, [$itemId])[$itemId];

            if ($targetBarcode === null) {
                self::assertAssignmentUnchanged($context, $targetId);
            }
            $this->rules->assertMovable($context);
            $this->rules->assertSource($source);
            self::assertUnblockable($context);
            $this->assertPutawayTarget($context, $target);
            $row = $this->rules->assertFreeQuantity(
                $this->stock->lockByKey($ownerId, $itemId, $source->id, $sourceStatus),
                $quantity,
                $source,
            );

            return $this->startReservedTask(
                $actor,
                TaskType::Unblock,
                $row,
                $target,
                StockStatus::Available,
                $quantity,
            );
        });
    }

    /** Feloldás igazolása a standard helyen, összerendelés nélküli cikknél a NEW_PART helyen. */
    public function confirmUnblock(
        Actor $actor,
        RequestId $requestId,
        int $taskId,
        string $targetBarcode,
    ): OperationResult {
        $actor->requireAny(Permission::TransferConfirm, Permission::StockBlock);
        $targetBarcode = Input::text($targetBarcode, 'Célhely');

        return $this->execute($actor, $requestId, 'confirm_unblock', [$taskId, $targetBarcode], function (
            int $request,
        ) use (
            $actor,
            $taskId,
            $targetBarcode,
        ): OperationResult {
            [$task, $locked, $context] = $this->lockOpenTask($actor, $taskId, [TaskType::Unblock]);
            $target = $locked[$task->targetLocationId];
            $this->rules->assertScanned($target, $targetBarcode);
            $this->rules->assertMovable($context);
            $this->rules->assertSource($locked[$task->sourceLocationId]);
            self::assertUnblockable($context);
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

            return $this->completeReservedTask($request, $actor, $task, $target, MovementType::Unblock);
        });
    }

    /**
     * Zárolás vagy feloldás lemondása: a feladat foglalása megszűnik. Nyitott „nem fér el” jelzés mellett is
     * engedett, mert árut nem mozgat, és a standard helyet érintő feladat a jelzés rendezését akadályozza.
     */
    public function cancelBlocking(Actor $actor, RequestId $requestId, int $taskId): OperationResult
    {
        $actor->requireAny(Permission::StockBlock);

        return $this->execute($actor, $requestId, 'cancel_blocking', [$taskId], function () use (
            $actor,
            $taskId,
        ): OperationResult {
            [$task] = $this->lockOpenTask($actor, $taskId, [TaskType::Block, TaskType::Unblock]);
            $this->ledger->changeReservation($this->taskStockRow($task), -$task->quantity);
            $this->tasks->cancel($taskId, $actor->userId);

            return self::taskResult($task, TaskStatus::Cancelled, $task->sourceLocationId);
        });
    }

    /** Zárolt áru selejtezése, kötelező indokkal. */
    public function scrap(
        Actor $actor,
        RequestId $requestId,
        string $blockedBarcode,
        string $itemCode,
        StockStatus $status,
        int $quantity,
        string $reason,
    ): OperationResult {
        $actor->requireAny(Permission::StockScrap);
        $blockedBarcode = Input::text($blockedBarcode, 'Zárolt áru helye');
        $itemCode = Input::text($itemCode, 'Cikk');
        $reason = Input::text($reason, 'Selejtezés indoka', 500);
        Input::assertQuantity($quantity);
        $payload = [$blockedBarcode, $itemCode, $status->value, $quantity, $reason];

        return $this->execute($actor, $requestId, 'scrap', $payload, function (int $request) use (
            $actor,
            $blockedBarcode,
            $itemCode,
            $status,
            $quantity,
            $reason,
        ): OperationResult {
            [$seen, $ownerId] = $this->scannedSource($actor, $blockedBarcode, LocationType::Blocked);
            $itemId = $this->itemIdByCode($ownerId, $itemCode);

            $source = self::unchangedOwner($this->locks->locations([$seen->id])[$seen->id], $ownerId);
            $this->locks->stock($ownerId, [$itemId], [$source->id]);
            $context = $this->locks->items($ownerId, [$itemId])[$itemId];

            $this->rules->assertMovable($context);
            $this->rules->assertSource($source);
            $row = $this->rules->assertFreeQuantity(
                $this->stock->lockByKey($ownerId, $itemId, $source->id, $status),
                $quantity,
                $source,
            );
            $operationId = $this->ledger->remove(
                new Booking($request, $actor, MovementType::Scrap, $quantity, new MovementNote(reasonText: $reason)),
                $row,
            );

            return new OperationResult($ownerId, $itemId, $quantity, $source->id, operationId: $operationId);
        });
    }

    // ---------------------------------------------------------------- Foglalás

    /**
     * Rendelés tételeinek foglalása a standard helyeken: vagy mindegyik sikerül, vagy egyik sem.
     * Nyitott jelzés és áthelyezés mellett is engedett.
     *
     * @param list<ReservationLine> $lines
     */
    public function reserve(
        Actor $actor,
        RequestId $requestId,
        int $ownerId,
        Reference $order,
        array $lines,
    ): OperationResult {
        return $this->changeReservations($actor, $requestId, 'reserve', $ownerId, $order, $lines, function (
            ItemContext $context,
            Location $location,
            ?StockRow $row,
            int $quantity,
        ): StockRow {
            if ($context->item->status === ItemStatus::Discontinued) {
                throw self::itemStatusNotAllowed($context, 'nem foglalható');
            }
            $this->rules->assertSource($location);

            return $this->rules->assertFreeQuantity($row, $quantity, $location);
        });
    }

    /**
     * Rendelési foglalás oldása. A tárhely állapotától független. A nyitott zárolások által lefoglalt
     * mennyiséghez nem nyúlhat.
     *
     * @param list<ReservationLine> $lines
     */
    public function releaseReservation(
        Actor $actor,
        RequestId $requestId,
        int $ownerId,
        Reference $order,
        array $lines,
    ): OperationResult {
        return $this->changeReservations($actor, $requestId, 'release_reservation', $ownerId, $order, $lines, function (
            ItemContext $context,
            Location $location,
            ?StockRow $row,
            int $quantity,
        ): StockRow {
            $reserved = ($row->reservedQuantity ?? 0) - $context->reservedByBlocking($location->id);
            if ($row === null || $reserved < $quantity) {
                throw new ConflictException(
                    ErrorCode::InsufficientReservation,
                    "A(z) {$context->item->itemNumber} cikkből rendelésre csak {$reserved} db foglalt, "
                    . "{$quantity} db nem oldható fel.",
                    ['item_id' => $context->item->id, 'reserved' => $reserved, 'requested' => $quantity],
                );
            }

            return $row;
        });
    }

    // ---------------------------------------------------------------- Összerendelés

    /**
     * Kivezetett cikk összerendelésének felbontása a helyszínen, a hely szkennelésével.
     *
     * @param bool $foundEmpty ha a hely fizikailag nem üres, felbontás helyett leltárkérés készül
     */
    public function releaseAssignment(
        Actor $actor,
        RequestId $requestId,
        int $itemId,
        string $locationBarcode,
        bool $foundEmpty,
    ): OperationResult {
        $actor->requireAny(Permission::AssignmentRelease);
        $locationBarcode = Input::text($locationBarcode, 'Tárhely');
        $payload = [$itemId, $locationBarcode, $foundEmpty];

        return $this->execute($actor, $requestId, 'release_assignment', $payload, function () use (
            $actor,
            $requestId,
            $itemId,
            $locationBarcode,
            $foundEmpty,
        ): OperationResult {
            $ownerId = $this->assertItemVisible($actor, $itemId);
            $locationId = $this->assignedLocationId($ownerId, $itemId);

            $location = $this->locks->locations([$locationId])[$locationId];
            $this->locks->allStock($ownerId, $itemId);
            $context = $this->locks->items($ownerId, [$itemId])[$itemId];

            self::assertAssignmentUnchanged($context, $locationId);
            $this->rules->assertScanned($location, $locationBarcode);
            if ($context->item->status !== ItemStatus::Discontinued) {
                throw self::itemStatusNotAllowed($context, 'csak kivezetett cikk összerendelése bontható fel');
            }
            $this->closureCheck->assertClosable($context);

            if (!$foundEmpty) {
                $countRequestId = $this->countRequests->add(
                    $ownerId,
                    $locationId,
                    $itemId,
                    CountReason::LocationNotEmpty,
                    null,
                    $actor->userId,
                );

                return new OperationResult(
                    $ownerId,
                    $itemId,
                    locationId: $locationId,
                    countRequestId: $countRequestId,
                );
            }

            $assignmentId = $context->assignment->id
                ?? throw new LogicException('A felbontandó összerendelés hiányzik.');
            $this->assignments->delete($assignmentId);
            $this->ledger->tidyLocation($ownerId, $itemId, $locationId);
            $this->audit->record(
                $actor,
                $ownerId,
                'assignment.release',
                'location_assignment',
                $assignmentId,
                $requestId,
                ['item_id' => $itemId, 'location_id' => $locationId],
            );

            return new OperationResult($ownerId, $itemId, locationId: $locationId);
        });
    }

    // ---------------------------------------------------------------- Végrehajtás és ismétlés

    /**
     * @param array<int, mixed> $payload a kérés tartalma; ebből készül az ismétlést ellenőrző lenyomat
     * @param callable(int): OperationResult $work a processed_requests azonosítóját kapja
     */
    private function execute(
        Actor $actor,
        RequestId $requestId,
        string $action,
        array $payload,
        callable $work,
    ): OperationResult {
        try {
            return OperationResult::fromArray($this->requests->run(
                $actor,
                $requestId,
                $action,
                $payload,
                static fn (int $request): array => $work($request)->toArray(),
            ));
        } catch (PDOException $e) {
            throw self::duplicateKeyError($e) ?? self::quantityLimitError($e) ?? $e;
        }
    }

    /** Az adatbázis végső védelme; a zárolások miatt a service ellenőrzése rendszerint előbb jelez. */
    private static function duplicateKeyError(PDOException $e): ?ConflictException
    {
        if (($e->errorInfo[1] ?? null) !== 1062) {
            return null;
        }
        $message = $e->getMessage();
        [$code, $text] = match (true) {
            str_contains($message, 'uq_location_assignments_location'),
            str_contains($message, 'uq_transfer_tasks_open_full_target')
                => [ErrorCode::LocationNotFree, 'A tárhely időközben foglalt lett. Válasszon másikat.'],
            str_contains($message, 'uq_no_fit_reports_open_item')
                => [ErrorCode::ItemHasNoFitReport, 'A cikkre már van nyitott „nem fér el” jelzés.'],
            str_contains($message, 'uq_transfer_tasks_open_full_item')
                => [ErrorCode::ItemInTransfer, 'A cikk áthelyezése már folyamatban van.'],
            default => [ErrorCode::ConcurrentChange, 'Az adatok időközben megváltoztak. Kezdje újra a műveletet.'],
        };

        return new ConflictException($code, $text, previous: $e);
    }

    /** A készletsor mennyisége túllépné az oszlop felső határát (1264). */
    private static function quantityLimitError(PDOException $e): ?ConflictException
    {
        if (($e->errorInfo[1] ?? null) !== 1264) {
            return null;
        }

        return new ConflictException(
            ErrorCode::QuantityLimitExceeded,
            'A művelet után a készlet meghaladná a nyilvántartható legnagyobb darabszámot. Ellenőrizze a mennyiséget.',
            previous: $e,
        );
    }

    // ---------------------------------------------------------------- Rekordok feloldása és láthatósága

    /** @return int a cikk tulajdonosa */
    private function assertItemVisible(Actor $actor, int $itemId, ?int $expectedOwnerId = null): int
    {
        $item = $this->items->find($itemId);
        if ($item === null
            || !$actor->canSeeOwner($item->ownerId)
            || ($expectedOwnerId !== null && $item->ownerId !== $expectedOwnerId)
        ) {
            throw new NotFoundException(ErrorCode::ItemNotFound, 'A cikk nem található.');
        }

        return $item->ownerId;
    }

    private function locationByBarcode(Actor $actor, string $barcode): Location
    {
        $location = $this->locations->findByBarcode($barcode);
        if ($location === null || ($location->ownerId !== null && !$actor->canSeeOwner($location->ownerId))) {
            throw new NotFoundException(ErrorCode::LocationNotFound, 'A tárhely nem található.');
        }

        return $location;
    }

    /**
     * A szkennelt forráshely és annak tulajdonosa. A tulajdonost a hely adja, nem a cikkszkennelés.
     *
     * @return array{Location, int}
     */
    private function scannedSource(Actor $actor, string $barcode, LocationType ...$types): array
    {
        $location = $this->locationByBarcode($actor, $barcode);
        StockRules::assertType($location, ...$types);

        return [
            $location,
            $location->ownerId ?? throw new ConflictException(
                ErrorCode::InsufficientStock,
                "A(z) {$location->barcode} tárhely üres.",
                ['location' => $location->barcode, 'free' => 0],
            ),
        ];
    }

    private function itemIdByCode(int $ownerId, string $code): int
    {
        $ids = $this->items->idsByCode($ownerId, $code);
        if (count($ids) > 1) {
            throw self::itemAmbiguous();
        }

        return $ids[0] ?? throw new NotFoundException(ErrorCode::ItemNotFound, 'A cikk nem található.');
    }

    private static function itemAmbiguous(): ConflictException
    {
        return new ConflictException(
            ErrorCode::ItemAmbiguous,
            'A kód az egyik cikk vonalkódja és egy másik cikkszáma is. Jelezze az adminisztrátornak.',
        );
    }

    /**
     * A szkennelt kód feloldása a kolli cikkei között (spec-02, 3.6): a törzs másik cikkének azonos kódja nem számít.
     * A kolliban nem szereplő cikket az InboundGateway::lockForReceipt() utasítja el, az avizó állapota után. A nem
     * létező cikktől a details különbözteti meg, mert a teendő eltér.
     */
    private function packageItemId(int $ownerId, int $packageId, string $code): int
    {
        $ids = $this->items->idsByCode($ownerId, $code);
        if ($ids === []) {
            throw new ConflictException(
                ErrorCode::ItemNotOnNotice,
                'A cikk nem szerepel az avizón.',
                ['known_item' => false],
            );
        }
        $onPackage = $this->inbound->itemsOnPackage($packageId, $ids);
        if (count($onPackage) > 1) {
            throw self::itemAmbiguous();
        }

        return $onPackage[0] ?? $ids[0];
    }

    private function assertOwnerActive(int $ownerId): void
    {
        if ($this->owners->lockIsActive($ownerId) !== true) {
            throw new ConflictException(ErrorCode::OwnerInactive, 'A tulajdonos inaktív, áru nem vehető át.');
        }
    }

    private function assignedLocationId(int $ownerId, int $itemId): int
    {
        return $this->assignments->findForItem($ownerId, $itemId)->locationId ?? throw new ConflictException(
            ErrorCode::ItemHasNoLocation,
            'A cikknek nincs standard tárhelye.',
        );
    }

    private function visibleReport(Actor $actor, int $reportId): NoFitReport
    {
        $report = $this->reports->find($reportId);
        if ($report === null || !$actor->canSeeOwner($report->ownerId)) {
            throw new NotFoundException(ErrorCode::ReportNotFound, 'A jelzés nem található.');
        }

        return $report;
    }

    /** A helyek zárolása után hívandó. */
    private function lockOpenReport(NoFitReport $seen): ItemContext
    {
        $context = $this->locks->items($seen->ownerId, [$seen->itemId])[$seen->itemId];
        if ($context->openReport?->id !== $seen->id) {
            throw new ConflictException(ErrorCode::ReportClosed, 'A jelzést már lezárták.');
        }

        return $context;
    }

    /**
     * Zárolja a feladatot, minden általa használt helyet és a cikket.
     *
     * @param list<TaskType> $types
     * @param list<int> $extraLocationIds
     * @return array{TransferTask, array<int, Location>, ItemContext}
     */
    private function lockOpenTask(Actor $actor, int $taskId, array $types, array $extraLocationIds = []): array
    {
        $seen = $this->tasks->find($taskId);
        if ($seen === null || !$actor->canSeeOwner($seen->ownerId)) {
            throw new NotFoundException(ErrorCode::TaskNotFound, 'A feladat nem található.');
        }
        if (!in_array($seen->type, $types, true)) {
            throw new ConflictException(ErrorCode::TaskWrongType, 'A művelet ennél a feladatnál nem értelmezett.');
        }

        $locked = $this->locks->locations([...$seen->locationIds(), ...$extraLocationIds]);
        $this->locks->stock($seen->ownerId, [$seen->itemId], $seen->locationIds());
        $context = $this->locks->items($seen->ownerId, [$seen->itemId])[$seen->itemId];

        $task = $context->openTasks[$taskId]
            ?? throw new ConflictException(ErrorCode::TaskClosed, 'A feladatot már lezárták.');
        if ($task->locationIds() !== $seen->locationIds()) {
            throw new RetryTransaction('A feladat helyei időközben megváltoztak.');
        }

        return [$task, $locked, $context];
    }

    // ---------------------------------------------------------------- Részlépések

    /** A téves mennyiség már elhagyta az átvételi helyet: a készletet a leltár javítja majd. */
    private function requestReceiptCount(
        Actor $actor,
        PackageReceipt $receipt,
        int $actualQuantity,
        string $reason,
        ?Location $countLocation,
    ): OperationResult {
        if ($countLocation === null) {
            throw new ConflictException(
                ErrorCode::CountLocationRequired,
                'A különbség már nincs meg az átvételi helyen. Adja meg azt a helyet, ahová a téves mennyiség került.',
            );
        }
        $this->rules->assertHeldBy($countLocation, $receipt->ownerId);
        $countRequestId = $this->countRequests->add(
            $receipt->ownerId,
            $countLocation->id,
            $receipt->itemId,
            CountReason::ReceiptError,
            null,
            $actor->userId,
            $receipt->id,
        );
        $this->inbound->recordCountRequested($receipt, $actor->userId, $reason, $actualQuantity);

        return new OperationResult(
            $receipt->ownerId,
            $receipt->itemId,
            $actualQuantity,
            $countLocation->id,
            countRequestId: $countRequestId,
            stockStatus: $receipt->status,
            receiptId: $receipt->id,
        );
    }

    private static function packageReference(int $packageId): Reference
    {
        return new Reference('INBOUND_PACKAGE', $packageId);
    }

    /** A cikk csak a saját standard helyére kerülhet; ha még nincs ilyen, NEW_PART helyre. */
    private function assertPutawayTarget(ItemContext $context, Location $target): void
    {
        $ownerId = $context->item->ownerId;
        $standardId = $context->assignment?->locationId;
        if ($standardId === null) {
            $this->rules->assertSharedTarget($target, LocationType::NewPart, $ownerId);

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
        $this->rules->assertTarget($target, LocationType::Storage, $ownerId);
    }

    private function assertTransferCanStart(ItemContext $context, Location $source): void
    {
        $ownerId = $context->item->ownerId;
        if ($this->picking->hasStartedPick($ownerId, $context->item->id, $source->id)) {
            throw new ConflictException(
                ErrorCode::PickInProgress,
                "A(z) {$source->barcode} helyen megkezdett szedés van, előbb azt kell befejezni.",
                ['location' => $source->barcode],
            );
        }
        $taskIds = array_keys($this->locks->openTasksAt($source->id));
        if ($taskIds !== []) {
            throw self::openTaskOnLocation($source, $taskIds);
        }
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

    /** @param array<int, Location> $locked */
    private function assertPreviousTargetConfirmed(TransferTask $task, array $locked): void
    {
        if ($task->previousTargetLocationId !== null) {
            $barcode = $locked[$task->previousTargetLocationId]->barcode;
            throw new ConflictException(
                ErrorCode::PreviousTargetNotConfirmed,
                "Előbb igazolni kell, hogy a korábbi célhely ({$barcode}) üres.",
                ['location' => $barcode],
            );
        }
    }

    /** @param array<int, Location> $locked */
    private function reversePutaway(
        int $request,
        Actor $actor,
        TransferTask $task,
        Location $source,
        array $locked,
    ): int {
        $quantity = $task->outstandingQuantity ?? throw new LogicException('Hiányzik a kint lévő mennyiség.');
        $receiving = $locked[$task->outstandingLocationId];
        $this->rules->assertSource($source, lockedAllowed: true);
        $this->rules->assertSharedTarget($receiving, LocationType::Receiving, $task->ownerId);

        $row = $this->taskStockRow($task);
        if ($row->free() < $quantity) {
            throw new ConflictException(
                ErrorCode::CancelBelowReserved,
                "Az áthelyezés nem mondható le: a visszakönyvelés után a(z) {$source->barcode} helyen kevesebb áru "
                . "maradna a foglaltnál ({$row->reservedQuantity} db). A célhely módosítható.",
                ['location' => $source->barcode, 'reserved' => $row->reservedQuantity],
            );
        }

        return $this->ledger->move(
            new Booking($request, $actor, MovementType::Reversal, $quantity, new MovementNote(
                new Reference('TRANSFER_TASK', $task->id),
                self::REASON_TRANSFER_CANCELLED,
                reversesOperationId: $task->putawayOperationId,
            )),
            $row,
            $receiving,
            StockStatus::Available,
        );
    }

    private function startReservedTask(
        Actor $actor,
        TaskType $type,
        StockRow $row,
        Location $target,
        StockStatus $targetStatus,
        int $quantity,
    ): OperationResult {
        $this->ledger->changeReservation($row, $quantity);
        $taskId = $this->tasks->add(
            $type,
            $row->ownerId,
            $row->itemId,
            $row->locationId,
            $target->id,
            $row->status,
            $targetStatus,
            $quantity,
            $actor->userId,
            unblockToNewPart: $type === TaskType::Unblock && $target->type === LocationType::NewPart,
        );

        return new OperationResult(
            $row->ownerId,
            $row->itemId,
            $quantity,
            $target->id,
            taskId: $taskId,
            taskStatus: TaskStatus::Pending,
        );
    }

    private function completeReservedTask(
        int $request,
        Actor $actor,
        TransferTask $task,
        Location $target,
        MovementType $type,
    ): OperationResult {
        $operationId = $this->ledger->move(
            new Booking($request, $actor, $type, $task->quantity, self::taskNote($task)),
            $this->taskStockRow($task),
            $target,
            $task->targetStockStatus,
            releasedReservation: $task->quantity,
        );
        $this->tasks->complete($task->id, $actor->userId);

        return self::taskResult($task, TaskStatus::Completed, $target->id, $operationId);
    }

    private function taskStockRow(TransferTask $task): StockRow
    {
        return $this->stock->lockByKey(
            $task->ownerId,
            $task->itemId,
            $task->sourceLocationId,
            $task->sourceStockStatus,
        ) ?? throw new LogicException("A(z) {$task->id} feladat forráskészlete hiányzik.");
    }

    /**
     * @param list<ReservationLine> $lines
     * @param callable(ItemContext, Location, ?StockRow, int): StockRow $check
     */
    private function changeReservations(
        Actor $actor,
        RequestId $requestId,
        string $action,
        int $ownerId,
        Reference $order,
        array $lines,
        callable $check,
    ): OperationResult {
        $actor->requireAny(Permission::StockReserve);
        if ($lines === []) {
            throw new ValidationException(ErrorCode::InvalidInput, 'Legalább egy tétel szükséges.');
        }
        // Egy cikk több rendelési sorban is szerepelhet; a szabad mennyiséget együtt kell vizsgálni.
        $quantities = [];
        foreach ($lines as $line) {
            $quantities[$line->itemId] = ($quantities[$line->itemId] ?? 0) + $line->quantity;
        }
        ksort($quantities);
        $payload = [
            $ownerId,
            $order->type,
            $order->id,
            array_map(static fn (ReservationLine $line): array => [$line->itemId, $line->quantity], $lines),
        ];

        return $this->execute($actor, $requestId, $action, $payload, function () use (
            $actor,
            $action,
            $ownerId,
            $order,
            $lines,
            $quantities,
            $check,
        ): OperationResult {
            $locationIds = [];
            foreach (array_keys($quantities) as $itemId) {
                $this->assertItemVisible($actor, $itemId, $ownerId);
                $locationIds[$itemId] = $this->assignedLocationId($ownerId, $itemId);
            }
            $locked = $this->locks->locations(array_values($locationIds));
            $this->locks->stock($ownerId, array_keys($quantities), array_values($locationIds));
            $contexts = $this->locks->items($ownerId, array_keys($quantities));

            foreach ($quantities as $itemId => $quantity) {
                $locationId = $locationIds[$itemId];
                self::assertAssignmentUnchanged($contexts[$itemId], $locationId);
                $row = $check(
                    $contexts[$itemId],
                    $locked[$locationId],
                    $this->stock->lockByKey($ownerId, $itemId, $locationId, StockStatus::Available),
                    $quantity,
                );
                $this->ledger->changeReservation($row, $action === 'reserve' ? $quantity : -$quantity);
            }
            if ($action === 'reserve') {
                $this->orders->reserved($ownerId, $order, $lines);
            } else {
                $this->orders->released($ownerId, $order, $lines);
            }

            return new OperationResult($ownerId, quantity: array_sum($quantities));
        });
    }

    private static function unchangedOwner(Location $locked, int $ownerId): Location
    {
        if ($locked->ownerId !== $ownerId) {
            throw new RetryTransaction('A tárhely tulajdonosa időközben megváltozott.');
        }

        return $locked;
    }

    private static function assertAssignmentUnchanged(ItemContext $context, int $locationId): void
    {
        if ($context->assignment?->locationId !== $locationId) {
            throw new RetryTransaction('A cikk tárhelye időközben megváltozott.');
        }
    }

    private static function assertUnblockable(ItemContext $context): void
    {
        $status = $context->item->status;
        if ($status === ItemStatus::Discontinued
            || ($status === ItemStatus::PhasingOut && $context->assignment === null)
        ) {
            throw self::itemStatusNotAllowed($context, 'nem oldható fel');
        }
    }

    private static function itemStatusNotAllowed(ItemContext $context, string $consequence): ConflictException
    {
        return new ConflictException(
            ErrorCode::ItemStatusNotAllowed,
            "A cikk állapota {$context->item->status->label()}: {$consequence}.",
            ['status' => $context->item->status->value],
        );
    }

    private static function taskNote(TransferTask $task): MovementNote
    {
        return new MovementNote(new Reference('TRANSFER_TASK', $task->id));
    }

    private static function taskResult(
        TransferTask $task,
        TaskStatus $status,
        int $locationId,
        ?int $operationId = null,
        ?int $countRequestId = null,
    ): OperationResult {
        return new OperationResult(
            $task->ownerId,
            $task->itemId,
            $task->quantity,
            $locationId,
            $operationId,
            $task->id,
            $status,
            $task->noFitReportId,
            $countRequestId,
        );
    }
}
