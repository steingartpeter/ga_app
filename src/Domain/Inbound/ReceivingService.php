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
use App\Domain\Stock\NoFitReportRepository;
use App\Domain\Stock\ScannedCodes;
use App\Domain\Stock\StockLocks;
use App\Domain\Stock\StockRules;
use App\Domain\User\Actor;
use App\Domain\User\Permission;

/**
 * A raktári dolgozó műveletei készlethatás nélkül (spec-02, 3.4 és 3.5). A kolliból való betárolás a
 * StockMovementService::receive() művelete. A kolli készre jelentését, újranyitását és a könyvelést az avizó, majd a
 * kolli zárja állítja sorba.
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
        private NoFitReportRepository $noFitReports,
        private ScannedCodes $codes,
        private StockLocks $stockLocks,
        private AuditLog $audit,
    ) {
    }

    /**
     * A kiválasztott szállítmány egy kollija lekerült az átvételi zónába. A beolvasott kód csak a kolliazonosítót
     * tartalmazza. Az első kolli a szállítmány minden avizóját megnyitja, a többi tulajdonosét is.
     *
     * @param string $zoneBarcode az átvételi zóna; bármennyi kolli állhat benne, bármelyik tulajdonosé
     */
    public function arrivePackage(
        Actor $actor,
        RequestId $requestId,
        int $shipmentId,
        string $packageNumber,
        string $zoneBarcode,
    ): InboundResult {
        $actor->requireAny(Permission::ReceiptConfirm);
        $packageNumber = Input::text($packageNumber, 'Kolliazonosító');
        $zoneBarcode = Input::text($zoneBarcode, 'Átvételi zóna');
        $payload = [$shipmentId, $packageNumber, $zoneBarcode];

        return $this->execute($actor, $requestId, 'inbound.arrive_package', $payload, function () use (
            $actor,
            $requestId,
            $shipmentId,
            $packageNumber,
            $zoneBarcode,
        ): InboundResult {
            $visible = array_any(
                $this->notices->ofShipment($shipmentId),
                static fn (Notice $notice): bool => $actor->canSeeOwner($notice->ownerId),
            );
            if (!$visible) {
                throw NoticeLocks::shipmentNotFound();
            }
            $zoneId = $this->codes->location($actor, $zoneBarcode)->id;
            StockRules::assertZone($this->stockLocks->locations([$zoneId])[$zoneId]);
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
            if ($package->status !== PackageStatus::Expected) {
                throw new ConflictException(
                    ErrorCode::PackageAlreadyArrived,
                    "A(z) {$package->number} kollit már átvették.",
                    ['package_id' => $package->id],
                );
            }

            $this->notices->arrivePackage($package->id, $zoneId, $actor->userId);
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
     * Téves beolvasás visszavonása, amíg a kolliból nem tároltak be, és nincs nyitott jelzése. Ha a szállítmányból
     * nem marad átvett kolli, minden avizója visszaáll ANNOUNCED állapotba, így a szállítmány újra visszavonható.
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
            $package->assertNotDone();
            if ($package->status !== PackageStatus::Arrived) {
                throw new ConflictException(
                    ErrorCode::PackageNotArrived,
                    "A(z) {$package->number} kollit még nem vették át.",
                );
            }
            if ($this->receipts->packageHasStock($packageId)) {
                throw new ConflictException(
                    ErrorCode::PackageHasReceipts,
                    "A(z) {$package->number} kolliból már tároltak be árut, az átvétele nem vonható vissza.",
                );
            }
            Package::assertNoOpenNoFit($this->noFitReports->openOnNotice($package->noticeId, $packageId));

            $this->notices->undoArrival($packageId);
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
                    'zone_location_id' => $package->zoneLocationId,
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
     * „Kolli kész”: a kipakolás lezárása, eltéréssel is. Amíg a kollihoz nyitott jelzés vagy abból indult áthelyezés
     * tartozik, a maradék még a kolliban van, ezért nem zárható le.
     */
    public function finishPackage(Actor $actor, RequestId $requestId, int $packageId): InboundResult
    {
        $actor->requireAny(Permission::ReceiptConfirm);

        return $this->execute($actor, $requestId, 'inbound.finish_package', [$packageId], function () use (
            $actor,
            $requestId,
            $packageId,
        ): InboundResult {
            [$notice, $package] = $this->lockReceivedPackage($actor, $packageId);
            $package->assertArrived();
            Package::assertNoOpenNoFit($this->noFitReports->openOnNotice($notice->id, $packageId));

            $this->notices->finishPackage($packageId, $actor->userId);
            $this->recordPackageStatus($actor, $requestId, $package, 'inbound_package.finish', PackageStatus::Done);

            return new InboundResult($notice->shipmentId, [$notice->id => $notice->status], [$packageId]);
        });
    }

    /** A kipakolás folytatása, ha a készre jelentett kolliban mégis maradt áru. */
    public function reopenPackage(Actor $actor, RequestId $requestId, int $packageId): InboundResult
    {
        $actor->requireAny(Permission::ReceiptConfirm);

        return $this->execute($actor, $requestId, 'inbound.reopen_package', [$packageId], function () use (
            $actor,
            $requestId,
            $packageId,
        ): InboundResult {
            // A zóna típusát az idegen kulcs újra ellenőrzi, és ehhez zárolja; a sorrend miatt az avizó előtt kell.
            $zoneId = $this->locks->visiblePackage($actor, $packageId)->zoneLocationId;
            $this->stockLocks->locations($zoneId === null ? [] : [$zoneId]);
            [$notice, $package] = $this->lockReceivedPackage($actor, $packageId);
            if ($package->status !== PackageStatus::Done) {
                throw new ConflictException(
                    ErrorCode::PackageNotDone,
                    "A(z) {$package->number} kolli nincs készre jelentve.",
                    ['package_id' => $packageId],
                );
            }

            $this->notices->reopenPackage($packageId);
            $this->recordPackageStatus($actor, $requestId, $package, 'inbound_package.reopen', PackageStatus::Arrived);

            return new InboundResult($notice->shipmentId, [$notice->id => $notice->status], [$packageId]);
        });
    }

    /** @return array{Notice, Package} a zárolt avizó és a kollija; az ANNOUNCED avizó kollija még várt */
    private function lockReceivedPackage(Actor $actor, int $packageId): array
    {
        $notice = $this->locks->notice($actor, $this->locks->visiblePackage($actor, $packageId)->noticeId);
        $notice->assertStatus(NoticeStatus::Receiving, NoticeStatus::Announced);

        return [$notice, $this->locks->package($packageId)];
    }

    private function recordPackageStatus(
        Actor $actor,
        RequestId $requestId,
        Package $package,
        string $action,
        PackageStatus $status,
    ): void {
        $this->audit->record(
            $actor,
            $package->ownerId,
            $action,
            'inbound_package',
            $package->id,
            $requestId,
            ['status' => $package->status->value, 'done_by' => $package->doneBy, 'done_at' => $package->doneAt],
            ['status' => $status->value],
        );
    }

    /**
     * Nincs megérkezett kolli, befejezett avizó és a helyszínen várakozó ismeretlen áru. Az avizók zárolása után
     * hívandó.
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
     * „Átvétel kész”: a szállítmányból több áru nem várható, és minden megérkezett kolli kész. Minden folyamatban lévő
     * avizót külön értékel: egyezésnél lezárja, eltérésnél a jogosultra vár. A korábban már befejezett avizókat nem
     * érinti.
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
            $this->assertPackagesDone($shipmentId);
            $result = [];
            foreach ($receiving as $notice) {
                $matches = $this->receipts->noticeMatches($notice->id) && !$this->unknownGoods->hasOpen($notice->id);
                $result[$notice->id] = $matches ? NoticeStatus::Closed : NoticeStatus::Discrepancy;
                $this->transitions->change($actor, $requestId, $notice, $result[$notice->id]);
            }

            return new InboundResult($shipmentId, $result);
        });
    }

    /** Az avizók zárolása után hívandó: ezután kolli állapota nem változhat. */
    private function assertPackagesDone(int $shipmentId): void
    {
        $open = $this->notices->packagesNotDone($shipmentId);
        if ($open !== []) {
            $numbers = implode(', ', array_column(array_slice($open, 0, 5), 'number')) . (count($open) > 5 ? ', …' : '');
            throw new ConflictException(
                ErrorCode::PackagesNotDone,
                "Az átvétel nem fejezhető be, amíg van kipakolásra váró kolli: {$numbers}.",
                ['packages' => array_map(
                    static fn (Package $p): array => ['id' => $p->id, 'package_number' => $p->number],
                    $open,
                )],
            );
        }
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
