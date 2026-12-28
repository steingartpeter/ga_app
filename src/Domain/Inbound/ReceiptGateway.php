<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

use App\Domain\Shared\ConflictException;
use App\Domain\Shared\ErrorCode;
use App\Domain\Stock\Gateway\InboundGateway;
use App\Domain\Stock\Gateway\PackageReceipt;
use App\Domain\Stock\PackageItemFinder;
use App\Domain\Stock\StockStatus;
use LogicException;

/**
 * A készletmodul csatlakozási pontja (spec-02, 3.6). A készletművelet nyitott tranzakciójában fut, a zárolási sorrend
 * végén: avizó → kolli → tételek. Az avizó zárja állítja sorba az átvételt, a javítást és a lezárást.
 */
final readonly class ReceiptGateway implements InboundGateway
{
    public function __construct(private NoticeRepository $notices, private ReceiptRepository $receipts)
    {
    }

    public function hasOpenNotice(int $ownerId, int $itemId): bool
    {
        return $this->notices->hasOpenNotice($ownerId, $itemId);
    }

    public function openNoticeNumbers(int $ownerId, int $itemId): array
    {
        return $this->notices->openNoticeNumbers($ownerId, $itemId);
    }

    public function packageOwner(int $packageId): ?int
    {
        return $this->notices->findPackage($packageId)?->ownerId;
    }

    public function itemsOnPackage(int $packageId, array $itemIds): array
    {
        return array_values(array_filter(
            $itemIds,
            fn (int $itemId): bool => $this->notices->itemOnPackage($packageId, $itemId),
        ));
    }

    public function isAdvised(int $packageId, int $itemId): ?bool
    {
        return $this->notices->isAdvised($packageId, $itemId);
    }

    public function lockForReceipt(int $packageId, int $itemId, int $quantity, bool $surplusConfirmed): void
    {
        $lines = $this->lockUnpackedLines($packageId, $itemId);
        if (!$lines[0]->isAdvised) {
            // A felvételével a jogosult már engedélyezte; várt mennyisége nincs, így megerősítendő többlete sem.
            return;
        }
        $expected = array_sum(array_map(static fn (NoticeLine $line): int => $line->expected, $lines));
        $received = array_sum(array_map(static fn (NoticeLine $line): int => $line->actual(), $lines));
        $total = $received + $quantity;
        if ($total > $expected && !$surplusConfirmed) {
            throw new ConflictException(
                ErrorCode::SurplusNotConfirmed,
                "A várt mennyiség {$expected} db, ezzel az átvétellel {$total} db lenne. "
                . 'Ellenőrizze a darabszámot, és erősítse meg a többletet.',
                ['expected' => $expected, 'received' => $received, 'total' => $total],
            );
        }
    }

    public function lockForNoFit(int $packageId, int $itemId): void
    {
        $this->lockUnpackedLines($packageId, $itemId);
    }

    public function recordReceipt(
        int $packageId,
        int $itemId,
        int $operationId,
        int $quantity,
        StockStatus $status,
    ): int {
        $receiptId = $this->receipts->add($packageId, $itemId, $operationId, $quantity);
        $lines = $this->receipts->lockLines($packageId, $itemId);
        foreach (ReceiptAllocation::distribute($lines, $quantity) as $lineId => $part) {
            $this->receipts->addPart($receiptId, $lineId, $part);
            $this->receipts->changeLine($lineId, $status, $part);
        }

        return $receiptId;
    }

    public function findReceipt(int $receiptId): ?PackageReceipt
    {
        return $this->receipts->find($receiptId);
    }

    public function lockForCorrection(int $receiptId): PackageReceipt
    {
        $receipt = $this->receipts->find($receiptId)
            ?? throw new LogicException("A(z) {$receiptId} átvétel nem létezik.");
        $this->lockPackage($receipt->packageId, NoticeStatus::Receiving, NoticeStatus::Discrepancy);
        $this->receipts->lockLines($receipt->packageId, $receipt->itemId);
        if (!$this->receipts->lockIsValid($receiptId)) {
            throw new ConflictException(
                ErrorCode::ReceiptNotValid,
                'Az átvételt már javították, vagy leltárra vár; ismét nem javítható.',
            );
        }

        return $receipt;
    }

    public function recordCorrection(
        PackageReceipt $receipt,
        int $userId,
        string $reason,
        int $reversalOperationId,
        ?int $operationId,
        int $quantity,
    ): int {
        foreach ($this->receipts->parts($receipt->id) as $lineId => $part) {
            $this->receipts->changeLine($lineId, $receipt->status, -$part);
        }
        $replacementId = $operationId === null ? null : $this->recordReceipt(
            $receipt->packageId,
            $receipt->itemId,
            $operationId,
            $quantity,
            $receipt->status,
        );
        $this->receipts->markReversed($receipt->id, $userId, $reason, $reversalOperationId, $replacementId);

        return $replacementId ?? $receipt->id;
    }

    public function recordCountRequested(PackageReceipt $receipt, int $userId, string $reason, int $quantity): void
    {
        $wrong = ReceiptAllocation::takeFromEnd(
            $this->receipts->parts($receipt->id),
            $receipt->quantity - $quantity,
        );
        foreach ($wrong as $lineId => $part) {
            $this->receipts->addCountPending($lineId, $part);
        }
        $this->receipts->markCountRequested($receipt->id, $userId, $reason, $quantity);
    }

    /** Kipakolásra váró kolli és a cikk tételei. @return non-empty-list<NoticeLine> */
    private function lockUnpackedLines(int $packageId, int $itemId): array
    {
        // Az ANNOUNCED avizónak nem lehet átvett kollija; az üzenet így a dolgozó teendőjét nevezi meg.
        $this->lockPackage($packageId, NoticeStatus::Receiving, NoticeStatus::Announced)->assertArrived();
        $lines = $this->receipts->lockLines($packageId, $itemId);

        return $lines !== [] ? $lines : throw PackageItemFinder::notOnNotice(['known_item' => true]);
    }

    private function lockPackage(int $packageId, NoticeStatus ...$allowed): Package
    {
        $missing = static fn (): LogicException => new LogicException("A(z) {$packageId} kolli nem létezik.");
        $noticeId = $this->notices->findPackage($packageId)->noticeId ?? throw $missing();
        $notice = $this->notices->lock($noticeId) ?? throw $missing();
        $notice->assertStatus(...$allowed);

        return $this->notices->lockPackage($packageId) ?? throw $missing();
    }
}
