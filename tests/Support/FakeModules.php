<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Stock\Gateway\InboundGateway;
use App\Domain\Stock\Gateway\InventoryGateway;
use App\Domain\Stock\Gateway\OrderGateway;
use App\Domain\Stock\Gateway\PickingGateway;
use App\Domain\Stock\Reference;

/** A még hiányzó szedési, rendelési és leltármodul beállítható helyettesítője; az avizókat a valódi modul is nézi. */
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
