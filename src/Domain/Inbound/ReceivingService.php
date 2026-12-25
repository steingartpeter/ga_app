<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

use App\Domain\Shared\AuditLog;
use App\Domain\Shared\ConflictException;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Input;
use App\Domain\Shared\NotFoundException;
use App\Domain\Shared\RequestExecutor;
use App\Domain\Shared\RequestId;
use App\Domain\User\Actor;
use App\Domain\User\Permission;

/**
 * A raktári dolgozó műveletei készlethatás nélkül (spec-02, 3.4 és 3.5). A tételek készletre vétele a
 * StockMovementService::receive() művelete.
 */
final readonly class ReceivingService
{
    public function __construct(
        private RequestExecutor $requests,
        private NoticeRepository $notices,
        private NoticeLocks $locks,
        private NoticeTransitions $transitions,
        private ReceiptRepository $receipts,
        private UnknownGoodsRepository $unknownGoods,
        private AuditLog $audit,
    ) {
    }

    /**
     * Kolli átvétele a kiválasztott szállítmányból. A beolvasott kód csak a kolliazonosítót tartalmazza. Az első kolli
     * a szállítmány minden avizóját megnyitja, a többi tulajdonosét is.
     */
    public function arrivePackage(
        Actor $actor,
        RequestId $requestId,
        int $shipmentId,
        string $packageNumber,
    ): InboundResult {
        $actor->requireAny(Permission::ReceiptConfirm);
        $packageNumber = Input::text($packageNumber, 'Kolliazonosító');

        return $this->execute($actor, $requestId, 'inbound.arrive_package', [$shipmentId, $packageNumber], function () use (
            $actor,
            $requestId,
            $shipmentId,
            $packageNumber,
        ): InboundResult {
            $visible = array_any(
                $this->notices->ofShipment($shipmentId),
                static fn (Notice $notice): bool => $actor->canSeeOwner($notice->ownerId),
            );
            if (!$visible) {
                throw NoticeLocks::shipmentNotFound();
            }
            $notices = $this->locks->shipment($shipmentId);
            // Az avizók zárolása után: a jogosult közben is felvehetett kollit.
            $packageId = $this->notices->packageIdInShipment($shipmentId, $packageNumber);
            $seen = $packageId === null ? null : $this->notices->findPackage($packageId);
            if ($seen === null || !$actor->canSeeOwner($seen->ownerId)) {
                throw new NotFoundException(
                    ErrorCode::PackageNotFound,
                    "A(z) {$packageNumber} kolli nem szerepel a szállítmányon.",
                );
            }
            foreach ($notices as $notice) {
                if ($notice->id === $seen->noticeId) {
                    $notice->assertStatus(NoticeStatus::Announced, NoticeStatus::Receiving);
                }
            }
            $package = $this->locks->package($seen->id);
            if ($package->status === PackageStatus::Arrived) {
                throw new ConflictException(
                    ErrorCode::PackageAlreadyArrived,
                    "A(z) {$package->number} kollit már átvették.",
                    ['package_id' => $package->id],
                );
            }

            $this->notices->setPackageArrival($package->id, $actor->userId);
            foreach ($notices as $notice) {
                if ($notice->status === NoticeStatus::Announced) {
                    $this->transitions->change($actor, $requestId, $notice, NoticeStatus::Receiving);
                }
            }

            return new InboundResult(
                $shipmentId,
                [$package->noticeId => NoticeStatus::Receiving],
                [$package->id],
            );
        });
    }

    /**
     * Téves beolvasás visszavonása, amíg a kollinak nincs készletre vett tétele. Ha a szállítmányból nem marad átvett
     * kolli, minden avizója visszaáll ANNOUNCED állapotba, így a szállítmány újra visszavonható.
     */
    public function undoArrival(Actor $actor, RequestId $requestId, int $packageId): InboundResult
    {
        $actor->requireAny(Permission::ReceiptConfirm);

        return $this->execute($actor, $requestId, 'inbound.undo_arrival', [$packageId], function () use (
            $actor,
            $requestId,
            $packageId,
        ): InboundResult {
            $seen = $this->locks->visiblePackage($actor, $packageId);
            $shipmentId = $this->locks->visibleNotice($actor, $seen->noticeId)->shipmentId;
            $notices = $this->locks->shipment($shipmentId);
            foreach ($notices as $notice) {
                if ($notice->id === $seen->noticeId) {
                    $notice->assertStatus(NoticeStatus::Receiving);
                }
            }
            $package = $this->locks->package($packageId);
            if ($package->status !== PackageStatus::Arrived) {
                throw new ConflictException(
                    ErrorCode::PackageNotArrived,
                    "A(z) {$package->number} kollit még nem vették át.",
                );
            }
            if ($this->receipts->packageHasStock($packageId)) {
                throw new ConflictException(
                    ErrorCode::PackageHasReceipts,
                    "A(z) {$package->number} kolliból már vettek készletre árut, az átvétele nem vonható vissza.",
                );
            }

            $this->notices->setPackageArrival($packageId, null);
            $this->audit->record(
                $actor,
                $package->ownerId,
                'inbound_package.undo_arrival',
                'inbound_package',
                $packageId,
                $requestId,
                [
                    'status' => $package->status->value,
                    'arrived_by' => $package->arrivedBy,
                    'arrived_at' => $package->arrivedAt,
                ],
                ['status' => PackageStatus::Expected->value],
            );

            $status = NoticeStatus::Receiving;
            if ($this->isUntouched($shipmentId, $notices)) {
                $status = NoticeStatus::Announced;
                foreach ($notices as $notice) {
                    $this->transitions->change($actor, $requestId, $notice, $status);
                }
            }

            return new InboundResult($shipmentId, [$package->noticeId => $status], [$packageId]);
        });
    }

    /**
     * Nincs átvett kolli, befejezett avizó és a helyszínen várakozó ismeretlen áru. Az avizók zárolása után hívandó.
     *
     * @param list<Notice> $notices a szállítmány összes avizója
     */
    private function isUntouched(int $shipmentId, array $notices): bool
    {
        return !$this->notices->hasArrivedPackage($shipmentId) && array_all(
            $notices,
            fn (Notice $n): bool => $n->status === NoticeStatus::Receiving && !$this->unknownGoods->hasOpen($n->id),
        );
    }

    /** A törzsben nem szereplő áru elkülönítve vár; készlethatása nincs. */
    public function reportUnknownGoods(
        Actor $actor,
        RequestId $requestId,
        int $noticeId,
        string $description,
        int $quantity,
        ?int $packageId = null,
    ): InboundResult {
        $actor->requireAny(Permission::ReceiptConfirm);
        $description = Input::text($description, 'Leírás', 500);
        Input::assertQuantity($quantity);
        $payload = [$noticeId, $description, $quantity, $packageId];

        return $this->execute($actor, $requestId, 'inbound.report_unknown_goods', $payload, function () use (
            $actor,
            $noticeId,
            $description,
            $quantity,
            $packageId,
        ): InboundResult {
            $notice = $this->locks->notice($actor, $noticeId);
            if ($packageId !== null && $this->locks->visiblePackage($actor, $packageId)->noticeId !== $noticeId) {
                throw new NotFoundException(ErrorCode::PackageNotFound, 'A kolli nem található.');
            }
            $notice->assertStatus(NoticeStatus::Receiving);

            return new InboundResult(
                $notice->shipmentId,
                [$noticeId => $notice->status],
                $packageId === null ? [] : [$packageId],
                unknownGoodsId: $this->unknownGoods->add($notice, $packageId, $description, $quantity, $actor->userId),
            );
        });
    }

    /**
     * „Átvétel kész”: a szállítmányból több áru nem várható. Minden folyamatban lévő avizót külön értékel: egyezésnél
     * lezárja, eltérésnél a jogosultra vár. A korábban már befejezett avizókat nem érinti.
     */
    public function finishReceiving(Actor $actor, RequestId $requestId, int $shipmentId): InboundResult
    {
        $actor->requireAny(Permission::ReceiptConfirm);

        return $this->execute($actor, $requestId, 'inbound.finish_receiving', [$shipmentId], function () use (
            $actor,
            $requestId,
            $shipmentId,
        ): InboundResult {
            $notices = $this->locks->wholeShipment($actor, $shipmentId);
            $receiving = array_filter($notices, static fn (Notice $n): bool => $n->status === NoticeStatus::Receiving);
            if ($receiving === []) {
                $notices[0]->assertStatus(NoticeStatus::Receiving);
            }
            $result = [];
            foreach ($receiving as $notice) {
                $matches = $this->receipts->noticeMatches($notice->id) && !$this->unknownGoods->hasOpen($notice->id);
                $result[$notice->id] = $matches ? NoticeStatus::Closed : NoticeStatus::Discrepancy;
                $this->transitions->change($actor, $requestId, $notice, $result[$notice->id]);
            }

            return new InboundResult($shipmentId, $result);
        });
    }

    /**
     * @param array<int, mixed> $payload
     * @param callable(): InboundResult $work
     */
    private function execute(
        Actor $actor,
        RequestId $requestId,
        string $action,
        array $payload,
        callable $work,
    ): InboundResult {
        return InboundResult::fromArray($this->requests->run(
            $actor,
            $requestId,
            $action,
            $payload,
            static fn (): array => $work()->toArray(),
        ));
    }
}
