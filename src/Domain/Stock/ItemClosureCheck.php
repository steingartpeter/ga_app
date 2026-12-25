<?php

declare(strict_types=1);

namespace App\Domain\Stock;

use App\Domain\Location\LocationRepository;
use App\Domain\Location\LocationStatus;
use App\Domain\Location\LocationType;
use App\Domain\Shared\ConflictException;
use App\Domain\Shared\ErrorCode;
use App\Domain\Stock\Gateway\InboundGateway;
use App\Domain\Stock\Gateway\InventoryGateway;
use App\Domain\Stock\Gateway\OrderGateway;
use App\Domain\Stock\Gateway\PickingGateway;

/** A kivezetés és az összerendelés-felbontás közös feltételei (spec 3.6). */
final readonly class ItemClosureCheck
{
    public function __construct(
        private StockLocks $locks,
        private LocationRepository $locations,
        private PickingGateway $picking,
        private OrderGateway $orders,
        private InboundGateway $inbound,
        private InventoryGateway $inventory,
    ) {
    }

    /** A hívó már zárolta a cikket. A hibaüzenet az összes akadályt felsorolja. */
    public function assertClosable(ItemContext $context): void
    {
        $ownerId = $context->item->ownerId;
        $itemId = $context->item->id;
        $locationId = $context->assignment?->locationId;
        $obstacles = [];

        $quantity = 0;
        foreach ($this->locks->allStock($ownerId, $itemId) as $row) {
            // Zárolt áru maradhat: a kivezetett cikk standard helye attól még felszabadulhat.
            if ($this->locations->find($row->locationId)?->type !== LocationType::Blocked) {
                $quantity += $row->quantity;
            }
        }
        if ($quantity > 0) {
            $obstacles['STOCK'] = "készlet: {$quantity} db";
        }
        if ($context->openReport !== null) {
            $obstacles['NO_FIT_REPORT'] = 'nyitott „nem fér el” jelzés';
        }
        if ($context->openTasks !== []) {
            $obstacles['TRANSFER_TASK'] = 'nyitott áthelyezés, zárolás vagy feloldás';
        }
        if ($this->picking->hasOpenPick($ownerId, $itemId)) {
            $obstacles['PICK'] = 'nyitott szedés';
        }
        if ($this->orders->hasOpenOrder($ownerId, $itemId)) {
            $obstacles['ORDER'] = 'nyitott rendelés';
        }
        if ($this->inbound->hasOpenNotice($ownerId, $itemId)) {
            $numbers = $this->inbound->openNoticeNumbers($ownerId, $itemId);
            $obstacles['INBOUND_NOTICE'] = 'nyitott avizó'
                . ($numbers === [] ? '' : ' (szállítmány: ' . implode(', ', $numbers) . ')');
        }
        if ($this->inventory->hasOpenCount($ownerId, $itemId, $locationId)
            || ($locationId !== null
                && $this->locations->find($locationId)?->status === LocationStatus::Counting)
        ) {
            $obstacles['COUNT'] = 'nyitott leltár';
        }

        if ($obstacles !== []) {
            throw new ConflictException(
                ErrorCode::ItemNotClosable,
                'A művelet akadálya: ' . implode('; ', $obstacles) . '.',
                ['obstacles' => array_keys($obstacles)],
            );
        }
    }
}
