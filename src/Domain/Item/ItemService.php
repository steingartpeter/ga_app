<?php

declare(strict_types=1);

namespace App\Domain\Item;

use App\Core\TransactionManager;
use App\Domain\Shared\AuditLog;
use App\Domain\Shared\ConflictException;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Input;
use App\Domain\Shared\NotFoundException;
use App\Domain\Stock\ItemClosureCheck;
use App\Domain\Stock\StockLocks;
use App\Domain\Tenant\OwnerRepository;
use App\Domain\User\Actor;
use App\Domain\User\Permission;
use PDOException;

/** Cikktörzs: létrehozás és életciklus. */
final readonly class ItemService
{
    public function __construct(
        private TransactionManager $transactions,
        private ItemRepository $items,
        private OwnerRepository $owners,
        private StockLocks $locks,
        private ItemClosureCheck $closureCheck,
        private AuditLog $audit,
    ) {
    }

    /** A cikkszám betűi nagybetűssé alakulnak; a vonalkód változatlan marad. */
    public function create(
        Actor $actor,
        int $ownerId,
        string $itemNumber,
        string $name,
        ?string $barcode = null,
    ): Item {
        $actor->requireAny(Permission::ItemManage);
        $itemNumber = Input::itemNumber($itemNumber);
        $name = Input::text($name, 'Megnevezés', 190);
        $barcode = $barcode === null ? null : Input::text($barcode, 'Vonalkód');

        try {
            return $this->transactions->run(
                function () use ($actor, $ownerId, $itemNumber, $name, $barcode): Item {
                    $active = $actor->canSeeOwner($ownerId) ? $this->owners->lockIsActive($ownerId) : null;
                    if ($active === null) {
                        throw new NotFoundException(ErrorCode::OwnerNotFound, 'A tulajdonos nem található.');
                    }
                    if (!$active) {
                        throw new ConflictException(ErrorCode::OwnerInactive, 'A tulajdonos inaktív.');
                    }
                    $id = $this->items->add($ownerId, $itemNumber, $name, $barcode);
                    $this->audit->record($actor, $ownerId, 'item.create', 'item', $id, new: [
                        'item_number' => $itemNumber,
                        'name' => $name,
                        'barcode' => $barcode,
                    ]);

                    return new Item($id, $ownerId, $itemNumber, $name, $barcode, ItemStatus::Active);
                },
            );
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) !== 1062) {
                throw $e;
            }
            throw str_contains($e->getMessage(), 'uq_items_owner_barcode')
                ? new ConflictException(
                    ErrorCode::ItemBarcodeExists,
                    'A tulajdonosnak már van cikke ezzel a vonalkóddal.',
                    previous: $e,
                )
                : new ConflictException(
                    ErrorCode::ItemNumberExists,
                    'A tulajdonosnak már van cikke ezzel a cikkszámmal.',
                    previous: $e,
                );
        }
    }

    /** ACTIVE → PHASING_OUT → DISCONTINUED, illetve vissza ACTIVE állapotba. */
    public function changeStatus(Actor $actor, int $itemId, ItemStatus $status): void
    {
        $actor->requireAny(Permission::ItemManage);

        $this->transactions->run(function () use ($actor, $itemId, $status): void {
            $seen = $this->items->find($itemId);
            if ($seen === null || !$actor->canSeeOwner($seen->ownerId)) {
                throw new NotFoundException(ErrorCode::ItemNotFound, 'A cikk nem található.');
            }
            if ($status === ItemStatus::Discontinued) {
                $this->locks->allStock($seen->ownerId, $itemId);
            }
            $context = $this->locks->items($seen->ownerId, [$itemId])[$itemId];

            $current = $context->item->status;
            if (!$current->canChangeTo($status)) {
                throw new ConflictException(
                    ErrorCode::ItemStatusChangeNotAllowed,
                    "A cikk állapota {$current->label()}, ebből nem lehet {$status->label()}.",
                    ['status' => $current->value],
                );
            }
            if ($status === ItemStatus::Discontinued) {
                $this->closureCheck->assertClosable($context);
            }

            $this->items->updateStatus($itemId, $status);
            $this->audit->record(
                $actor,
                $seen->ownerId,
                'item.change_status',
                'item',
                $itemId,
                old: ['status' => $current->value],
                new: ['status' => $status->value],
            );
        });
    }
}
