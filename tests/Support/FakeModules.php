<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Stock\Gateway\InboundGateway;
use App\Domain\Stock\Gateway\InventoryGateway;
use App\Domain\Stock\Gateway\OrderGateway;
use App\Domain\Stock\Gateway\PackageReceipt;
use App\Domain\Stock\Gateway\PickingGateway;
use App\Domain\Stock\Reference;
use App\Domain\Stock\StockStatus;

/** A még hiányzó szedési, rendelési és leltármodul beállítható helyettesítője; a beérkeztetés hívásai a valódi modult érik el. */
final class FakeModules implements PickingGateway, OrderGateway, InboundGateway, InventoryGateway
{
    public bool $startedPick = false;
    public bool $openPick = false;
    public bool $openOrder = false;
    public bool $openNotice = false;
    public bool $openCount = false;
    public bool $failing = false;

    /** @var list<list<int>> tulajdonos, cikk, régi hely, új hely */
    public array $redirects = [];

    public function __construct(private readonly InboundGateway $inbound)
    {
    }

    public function hasStartedPick(int $ownerId, int $itemId, int $locationId): bool
    {
        return $this->startedPick;
    }

    public function hasOpenPick(int $ownerId, int $itemId): bool
    {
        return $this->openPick;
    }

    public function redirectPendingPicks(int $ownerId, int $itemId, int $fromLocationId, int $toLocationId): void
    {
        $this->failIfAsked();
        $this->redirects[] = [$ownerId, $itemId, $fromLocationId, $toLocationId];
    }

    public function hasOpenOrder(int $ownerId, int $itemId): bool
    {
        return $this->openOrder;
    }

    public function reserved(int $ownerId, Reference $order, array $lines): void
    {
        $this->failIfAsked();
    }

    public function released(int $ownerId, Reference $order, array $lines): void
    {
        $this->failIfAsked();
    }

    public function hasOpenNotice(int $ownerId, int $itemId): bool
    {
        return $this->openNotice || $this->inbound->hasOpenNotice($ownerId, $itemId);
    }

    public function openNoticeNumbers(int $ownerId, int $itemId): array
    {
        return $this->inbound->openNoticeNumbers($ownerId, $itemId);
    }

    public function packageOwner(int $packageId): ?int
    {
        return $this->inbound->packageOwner($packageId);
    }

    public function itemsOnPackage(int $packageId, array $itemIds): array
    {
        return $this->inbound->itemsOnPackage($packageId, $itemIds);
    }

    public function isAdvised(int $packageId, int $itemId): ?bool
    {
        return $this->inbound->isAdvised($packageId, $itemId);
    }

    public function lockForReceipt(int $packageId, int $itemId, int $quantity, bool $surplusConfirmed): void
    {
        $this->inbound->lockForReceipt($packageId, $itemId, $quantity, $surplusConfirmed);
    }

    public function lockForNoFit(int $packageId, int $itemId): void
    {
        $this->inbound->lockForNoFit($packageId, $itemId);
    }

    public function recordReceipt(int $packageId, int $itemId, int $operationId, int $quantity, StockStatus $status): int
    {
        $receiptId = $this->inbound->recordReceipt($packageId, $itemId, $operationId, $quantity, $status);
        $this->failIfAsked();

        return $receiptId;
    }

    public function findReceipt(int $receiptId): ?PackageReceipt
    {
        return $this->inbound->findReceipt($receiptId);
    }

    public function lockForCorrection(int $receiptId): PackageReceipt
    {
        return $this->inbound->lockForCorrection($receiptId);
    }

    public function recordCorrection(
        PackageReceipt $receipt,
        int $userId,
        string $reason,
        int $reversalOperationId,
        ?int $operationId,
        int $quantity,
    ): int {
        $id = $this->inbound->recordCorrection($receipt, $userId, $reason, $reversalOperationId, $operationId, $quantity);
        $this->failIfAsked();

        return $id;
    }

    public function recordCountRequested(PackageReceipt $receipt, int $userId, string $reason, int $quantity): void
    {
        $this->inbound->recordCountRequested($receipt, $userId, $reason, $quantity);
        $this->failIfAsked();
    }

    public function hasOpenCount(int $ownerId, int $itemId, ?int $locationId): bool
    {
        return $this->openCount;
    }

    private function failIfAsked(): void
    {
        if ($this->failing) {
            throw new InjectedFault('A csatlakozó modul hibája.');
        }
    }
}
