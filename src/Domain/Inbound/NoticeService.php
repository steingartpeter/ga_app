<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

use App\Domain\Item\ItemRepository;
use App\Domain\Shared\AuditLog;
use App\Domain\Shared\ConflictException;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Input;
use App\Domain\Shared\NotFoundException;
use App\Domain\Shared\RequestExecutor;
use App\Domain\Shared\RequestId;
use App\Domain\Shared\ValidationException;
use App\Domain\Stock\NoFitReportRepository;
use App\Domain\Stock\StockLocks;
use App\Domain\Tenant\OwnerRepository;
use App\Domain\User\Actor;
use App\Domain\User\Permission;
use LogicException;
use PDOException;

/**
 * A jogosult műveletei: avizó nélküli áru engedélyezése (inbound.authorize), eltérés lezárása és visszavonás
 * (inbound.resolve). Készlethatásuk nincs.
 *
 * Ami a cikkre nyitott avizót hozhat létre, előbb a cikket, majd a tulajdonost zárolja (spec-02, 3.6): a kivezetés
 * ugyanazt a cikksort kéri, ezért vagy látja a nyitott avizót, vagy a felvétel előtt véglegesül. Kifutó és kivezetett
 * cikk is felvehető: az áruja átvételkor visszatartott állapotot kap.
 */
final readonly class NoticeService
{
    private const int MAX_PACKAGES = 500;
    /** Minden érintett cikk zárolódik, ezért a fájlok alapértelmezett sorkorlátja itt is érvényes. */
    private const int MAX_LINES = 2000;

    public function __construct(
        private RequestExecutor $requests,
        private NoticeRepository $notices,
        private NoticeLocks $locks,
        private NoticeTransitions $transitions,
        private ReceiptRepository $receipts,
        private UnknownGoodsRepository $unknownGoods,
        private NoFitReportRepository $noFitReports,
        private StockLocks $stockLocks,
        private ItemRepository $items,
        private OwnerRepository $owners,
        private AuditLog $audit,
    ) {
    }

    // ---------------------------------------------------------------- Engedélyezés

    /**
     * Kézi szállítmány egy tulajdonos avizójával. Minden kollihoz kell a beszállítói számla száma, mert ez ismeri fel a
     * később mégis feldolgozott fájlt. Kivétel az eredeti avizóra hivatkozó felvétel: annak számlája már foglalt.
     *
     * @param list<ManualPackage> $packages
     * @param int|null $originalNoticeId a tulajdonos lezárt vagy visszavont avizója, amelynek áruja most érkezett meg
     */
    public function createManualShipment(
        Actor $actor,
        RequestId $requestId,
        int $ownerId,
        string $shipmentNumber,
        array $packages,
        ?int $originalNoticeId = null,
    ): InboundResult {
        $actor->requireAny(Permission::InboundAuthorize);
        $shipmentNumber = Input::text($shipmentNumber, 'Szállítmányazonosító');
        if ($packages === [] || count($packages) > self::MAX_PACKAGES) {
            throw new ValidationException(
                ErrorCode::InvalidInput,
                'A kézi avizóhoz legalább egy, legfeljebb ' . self::MAX_PACKAGES . ' kolli szükséges.',
            );
        }
        if (array_sum(array_map(static fn (ManualPackage $p): int => count($p->itemCodes), $packages)) > self::MAX_LINES) {
            throw new ValidationException(
                ErrorCode::InvalidInput,
                'Egy kézi avizóra legfeljebb ' . self::MAX_LINES . ' tétel vehető fel.',
            );
        }
        if (count(array_unique(array_column($packages, 'number'))) !== count($packages)) {
            throw self::packageExists();
        }
        if ($originalNoticeId === null && in_array(null, array_column($packages, 'invoiceNumber'), true)) {
            throw new ValidationException(
                ErrorCode::InvalidInput,
                'Kézi avizónál minden kollihoz meg kell adni a beszállítói számla számát.',
            );
        }
        $payload = [
            $ownerId,
            $shipmentNumber,
            array_map(static fn (ManualPackage $package): array => $package->toPayload(), $packages),
            $originalNoticeId,
        ];

        return $this->execute($actor, $requestId, 'inbound.create_manual', $payload, function () use (
            $actor,
            $requestId,
            $ownerId,
            $shipmentNumber,
            $packages,
            $originalNoticeId,
        ): InboundResult {
            if (!$actor->canSeeOwner($ownerId)) {
                throw self::ownerNotFound();
            }
            $itemIds = $this->lockItems($ownerId, $packages);
            if ($originalNoticeId !== null) {
                $original = $this->locks->visibleNotice($actor, $originalNoticeId);
                if ($original->ownerId !== $ownerId) {
                    throw new NotFoundException(ErrorCode::NoticeNotFound, 'Az avizó nem található.');
                }
                // Végleges állapot, ezért zárolás nélkül is érvényes marad.
                $original->assertStatus(NoticeStatus::Closed, NoticeStatus::Cancelled);
            }
            if ($this->notices->shipmentExists($ownerId, $shipmentNumber)) {
                throw self::shipmentExists();
            }

            $shipmentId = $this->notices->addManualShipment($shipmentNumber, $actor->userId);
            $noticeId = $this->notices->addNotice($shipmentId, $shipmentNumber, $ownerId, $originalNoticeId);
            $notice = new Notice($noticeId, $shipmentId, $shipmentNumber, $ownerId, NoticeStatus::Announced);
            $packageIds = [];
            foreach ($packages as $index => $package) {
                $packageIds[] = $this->storePackage($notice, $package, $itemIds[$index]);
            }
            $this->audit->record(
                $actor,
                $ownerId,
                'inbound_notice.create_manual',
                'inbound_notice',
                $noticeId,
                $requestId,
                new: ['shipment_number' => $shipmentNumber, 'original_notice_id' => $originalNoticeId],
            );

            return new InboundResult($shipmentId, [$noticeId => $notice->status], $packageIds);
        });
    }

    /** A listán nem szereplő kolli felvétele a tulajdonos avizójára; a tételei nem avizáltak. */
    public function addPackage(
        Actor $actor,
        RequestId $requestId,
        int $noticeId,
        ManualPackage $package,
    ): InboundResult {
        $actor->requireAny(Permission::InboundAuthorize);
        $payload = [$noticeId, $package->toPayload()];

        return $this->execute($actor, $requestId, 'inbound.add_package', $payload, function () use (
            $actor,
            $requestId,
            $noticeId,
            $package,
        ): InboundResult {
            $seen = $this->locks->visibleNotice($actor, $noticeId);
            [$itemIds] = $this->lockItems($seen->ownerId, [$package]);
            // A kolliazonosító a teljes kamionon egyedi, különben a beolvasás nem lenne egyértelmű.
            $notice = array_find(
                $this->locks->shipment($seen->shipmentId),
                static fn (Notice $locked): bool => $locked->id === $noticeId,
            ) ?? throw new LogicException("A(z) {$noticeId} avizó nem létezik.");
            $notice->assertStatus(NoticeStatus::Announced, NoticeStatus::Receiving);
            if ($this->notices->packageIdInShipment($seen->shipmentId, $package->number) !== null) {
                throw self::packageExists();
            }

            $packageId = $this->storePackage($notice, $package, $itemIds);
            $this->audit->record(
                $actor,
                $notice->ownerId,
                'inbound_package.add',
                'inbound_package',
                $packageId,
                $requestId,
                new: ['notice_id' => $noticeId, 'package_number' => $package->number, 'item_ids' => $itemIds],
            );

            return new InboundResult($notice->shipmentId, [$noticeId => $notice->status], [$packageId]);
        });
    }

    /** Ismert, de a kolliban nem avizált cikk felvétele nulla várt mennyiséggel. */
    public function addLine(Actor $actor, RequestId $requestId, int $packageId, string $itemCode): InboundResult
    {
        $actor->requireAny(Permission::InboundAuthorize);
        $itemCode = Input::text($itemCode, 'Cikk');

        return $this->execute($actor, $requestId, 'inbound.add_line', [$packageId, $itemCode], function () use (
            $actor,
            $requestId,
            $packageId,
            $itemCode,
        ): InboundResult {
            $seen = $this->locks->visiblePackage($actor, $packageId);
            [[$itemId]] = $this->lockItems($seen->ownerId, [new ManualPackage($seen->number, [$itemCode])]);
            $notice = $this->locks->notice($actor, $seen->noticeId);
            $notice->assertStatus(NoticeStatus::Announced, NoticeStatus::Receiving);
            $this->locks->package($packageId)->assertNotDone();
            if ($this->notices->itemOnPackage($packageId, $itemId)) {
                throw self::itemOnPackage();
            }

            $lineId = $this->notices->addUnadvisedLine($packageId, $seen->ownerId, $itemId);
            $this->audit->record(
                $actor,
                $seen->ownerId,
                'inbound_line.add',
                'inbound_line',
                $lineId,
                $requestId,
                new: ['package_id' => $packageId, 'item_id' => $itemId],
            );

            return new InboundResult($notice->shipmentId, [$notice->id => $notice->status], [$packageId], $lineId);
        });
    }

    /** Az ismeretlen áru jelzésének lezárása: a cikk felvétele után átvették, vagy a fuvarozó visszavitte. */
    public function resolveUnknownGoods(
        Actor $actor,
        RequestId $requestId,
        int $unknownGoodsId,
        string $note,
    ): InboundResult {
        $actor->requireAny(Permission::InboundAuthorize);
        $note = Input::text($note, 'Megjegyzés', 500);
        $payload = [$unknownGoodsId, $note];

        return $this->execute($actor, $requestId, 'inbound.resolve_unknown_goods', $payload, function () use (
            $actor,
            $requestId,
            $unknownGoodsId,
            $note,
        ): InboundResult {
            $seen = $this->unknownGoods->find($unknownGoodsId);
            if ($seen === null || !$actor->canSeeOwner($seen->ownerId)) {
                throw new NotFoundException(ErrorCode::UnknownGoodsNotFound, 'A jelzés nem található.');
            }
            $notice = $this->locks->notice($actor, $seen->noticeId);
            if ($this->unknownGoods->lock($unknownGoodsId)?->isOpen !== true) {
                throw new ConflictException(ErrorCode::UnknownGoodsClosed, 'A jelzést már lezárták.');
            }
            $this->unknownGoods->resolve($unknownGoodsId, $actor->userId, $note);
            $this->audit->record(
                $actor,
                $seen->ownerId,
                'inbound_unknown_goods.resolve',
                'inbound_unknown_goods',
                $unknownGoodsId,
                $requestId,
                ['status' => 'OPEN'],
                ['status' => 'RESOLVED', 'note' => $note],
            );

            return new InboundResult(
                $notice->shipmentId,
                [$notice->id => $notice->status],
                $seen->packageId === null ? [] : [$seen->packageId],
                unknownGoodsId: $unknownGoodsId,
            );
        });
    }

    // ---------------------------------------------------------------- Lezárás

    /** Az eltérés tudomásulvétele; a tulajdonos a tényleges mennyiségekről kap visszajelzést. */
    public function closeDiscrepancy(Actor $actor, RequestId $requestId, int $noticeId, string $note): InboundResult
    {
        return $this->changeNotice(
            $actor,
            $requestId,
            'inbound.close_discrepancy',
            $noticeId,
            NoticeStatus::Discrepancy,
            NoticeStatus::Closed,
            Input::text($note, 'Megjegyzés', 500),
            fn (Notice $notice) => $this->assertNoUnknownGoods($notice),
        );
    }

    /** Mégis érkezett vagy előkerült áru: az átvétel folytatható. */
    public function reopen(Actor $actor, RequestId $requestId, int $noticeId): InboundResult
    {
        return $this->changeNotice(
            $actor,
            $requestId,
            'inbound.reopen',
            $noticeId,
            NoticeStatus::Discrepancy,
            NoticeStatus::Receiving,
            null,
            static fn (Notice $notice): null => null,
        );
    }

    /** Kézi avizó megszüntetése, ha minden átvételét nullára javították (spec-02, 4.2). */
    public function cancelManualNotice(Actor $actor, RequestId $requestId, int $noticeId, string $reason): InboundResult
    {
        return $this->changeNotice(
            $actor,
            $requestId,
            'inbound.cancel_manual',
            $noticeId,
            NoticeStatus::Receiving,
            NoticeStatus::Cancelled,
            Input::text($reason, 'Indok', 500),
            function (Notice $notice): void {
                if (!$this->notices->isManual($notice->shipmentId)) {
                    throw new ConflictException(
                        ErrorCode::NoticeNotManual,
                        'Fájlból érkezett avizó a megkezdett átvétel után nem szüntethető meg.',
                    );
                }
                if ($this->receipts->noticeHasStock($notice->id)) {
                    throw new ConflictException(
                        ErrorCode::NoticeHasReceipts,
                        'Az avizó csak akkor szüntethető meg, ha minden átvételét nullára javították.',
                    );
                }
                $this->assertNoUnknownGoods($notice);
                Package::assertNoOpenNoFit($this->noFitReports->openOnNotice($notice->id));
            },
        );
    }

    /** A szállítmány egyáltalán nem érkezett meg: minden avizója teljes hiánnyal zárul. */
    public function closeNotArrived(Actor $actor, RequestId $requestId, int $shipmentId, string $note): InboundResult
    {
        return $this->changeAnnounced(
            $actor,
            $requestId,
            'inbound.close_not_arrived',
            $shipmentId,
            NoticeStatus::Closed,
            Input::text($note, 'Megjegyzés', 500),
        );
    }

    /** Tévesen küldött szállítmány visszavonása az első kolli átvétele előtt. Visszajelzés nem készül. */
    public function cancelShipment(Actor $actor, RequestId $requestId, int $shipmentId, string $reason): InboundResult
    {
        return $this->changeAnnounced(
            $actor,
            $requestId,
            'inbound.cancel_shipment',
            $shipmentId,
            NoticeStatus::Cancelled,
            Input::text($reason, 'Indok', 500),
        );
    }

    // ---------------------------------------------------------------- Részlépések

    /** @param callable(Notice): void $check a zárolt avizó további feltételei */
    private function changeNotice(
        Actor $actor,
        RequestId $requestId,
        string $action,
        int $noticeId,
        NoticeStatus $from,
        NoticeStatus $to,
        ?string $note,
        callable $check,
    ): InboundResult {
        $actor->requireAny(Permission::InboundResolve);

        return $this->execute($actor, $requestId, $action, [$noticeId, $note], function () use (
            $actor,
            $requestId,
            $noticeId,
            $from,
            $to,
            $note,
            $check,
        ): InboundResult {
            $notice = $this->locks->notice($actor, $noticeId);
            $notice->assertStatus($from);
            $check($notice);
            $this->transitions->change($actor, $requestId, $notice, $to, $note);

            return new InboundResult($notice->shipmentId, [$noticeId => $to]);
        });
    }

    private function changeAnnounced(
        Actor $actor,
        RequestId $requestId,
        string $action,
        int $shipmentId,
        NoticeStatus $to,
        string $note,
    ): InboundResult {
        $actor->requireAny(Permission::InboundResolve);

        return $this->execute($actor, $requestId, $action, [$shipmentId, $note], function () use (
            $actor,
            $requestId,
            $shipmentId,
            $to,
            $note,
        ): InboundResult {
            $notices = $this->locks->wholeShipment($actor, $shipmentId);
            foreach ($notices as $notice) {
                $notice->assertStatus(NoticeStatus::Announced);
            }
            foreach ($notices as $notice) {
                $this->transitions->change($actor, $requestId, $notice, $to, $note);
            }

            return new InboundResult($shipmentId, array_fill_keys(array_column($notices, 'id'), $to));
        });
    }

    private function assertNoUnknownGoods(Notice $notice): void
    {
        if ($this->unknownGoods->hasOpen($notice->id)) {
            throw new ConflictException(
                ErrorCode::UnknownGoodsOpen,
                'Az avizón nyitott ismeretlenáru-jelzés van, előbb azt kell lezárni.',
            );
        }
    }

    /**
     * A kollik cikkeinek feloldása és zárolása, majd a tulajdonos ellenőrzése.
     *
     * @param list<ManualPackage> $packages
     * @return list<list<int>> kollinként a cikkek azonosítói
     */
    private function lockItems(int $ownerId, array $packages): array
    {
        $itemIds = [];
        foreach ($packages as $package) {
            $ids = array_map(fn (string $code): int => $this->itemId($ownerId, $code), $package->itemCodes);
            if (count(array_unique($ids)) !== count($ids)) {
                throw self::itemOnPackage();
            }
            $itemIds[] = $ids;
        }
        $this->stockLocks->itemRows(array_merge(...$itemIds));
        $active = $this->owners->lockIsActive($ownerId);
        if ($active === null) {
            throw self::ownerNotFound();
        }
        if (!$active) {
            throw new ConflictException(ErrorCode::OwnerInactive, 'A tulajdonos inaktív, áru nem vehető át.');
        }

        return $itemIds;
    }

    private function itemId(int $ownerId, string $code): int
    {
        $ids = $this->items->idsByCode($ownerId, $code);
        if (count($ids) > 1) {
            throw new ConflictException(
                ErrorCode::ItemAmbiguous,
                'A kód az egyik cikk vonalkódja és egy másik cikkszáma is. Jelezze az adminisztrátornak.',
            );
        }

        return $ids[0] ?? throw new NotFoundException(ErrorCode::ItemNotFound, "A(z) {$code} cikk nem található.");
    }

    /** @param list<int> $itemIds */
    private function storePackage(Notice $notice, ManualPackage $package, array $itemIds): int
    {
        $invoiceId = $package->invoiceNumber === null ? null : $this->invoiceId($notice, $package->invoiceNumber);
        $packageId = $this->notices->addUnadvisedPackage($notice, $invoiceId, $package->number, $package->type);
        foreach ($itemIds as $itemId) {
            $this->notices->addUnadvisedLine($packageId, $notice->ownerId, $itemId);
        }

        return $packageId;
    }

    private function invoiceId(Notice $notice, string $number): int
    {
        $known = $this->notices->invoiceIdOnNotice($notice->id, $number);
        if ($known === null && $this->notices->invoiceExists($notice->ownerId, $number)) {
            throw self::invoiceExists($number);
        }

        return $known ?? $this->notices->addInvoice($notice->id, $notice->ownerId, $number);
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
        try {
            return InboundResult::fromArray($this->requests->run(
                $actor,
                $requestId,
                $action,
                $payload,
                static fn (): array => $work()->toArray(),
            ));
        } catch (PDOException $e) {
            throw self::duplicateKeyError($e) ?? $e;
        }
    }

    /** Az ellenőrzés után egy párhuzamosan befogadott fájl is véglegesíthette ugyanazt az azonosítót. */
    private static function duplicateKeyError(PDOException $e): ?ConflictException
    {
        if (($e->errorInfo[1] ?? null) !== 1062) {
            return null;
        }

        return match (true) {
            str_contains($e->getMessage(), 'uq_inbound_notices_owner_number') => self::shipmentExists(),
            str_contains($e->getMessage(), 'uq_inbound_invoices_number') => self::invoiceExists(),
            default => null,
        };
    }

    private static function ownerNotFound(): NotFoundException
    {
        return new NotFoundException(ErrorCode::OwnerNotFound, 'A tulajdonos nem található.');
    }

    private static function shipmentExists(): ConflictException
    {
        return new ConflictException(
            ErrorCode::ShipmentExists,
            'A tulajdonosnak már van avizója ezzel a szállítmányazonosítóval.',
        );
    }

    private static function invoiceExists(?string $number = null): ConflictException
    {
        return new ConflictException(
            ErrorCode::InvoiceExists,
            'A beszállítói számla' . ($number === null ? '' : " ({$number})") . ' már szerepel egy másik avizón. '
            . 'Lezárt vagy visszavont avizó árujánál az eredeti avizóra kell hivatkozni, számlaszám nélkül.',
        );
    }

    private static function packageExists(): ConflictException
    {
        return new ConflictException(ErrorCode::PackageExists, 'Ez a kolliazonosító már szerepel a szállítmányon.');
    }

    private static function itemOnPackage(): ConflictException
    {
        return new ConflictException(ErrorCode::ItemOnPackage, 'A cikk már szerepel a kolliban.');
    }
}
