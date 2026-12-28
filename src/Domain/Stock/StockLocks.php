<?php

declare(strict_types=1);

namespace App\Domain\Stock;

use App\Domain\Item\Item;
use App\Domain\Item\ItemRepository;
use App\Domain\Location\Location;
use App\Domain\Location\LocationAssignmentRepository;
use App\Domain\Location\LocationRepository;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\NotFoundException;
use LogicException;

/**
 * A kötelező zárolási sorrend: tárhelyek → készletsorok → feladatok, jelzések → összerendelések → cikkek,
 * mindenütt növekvő id szerint. A sorokat elsődleges kulccsal, egyenként zárolja: egy tartományos
 * lekérdezés a végrehajtási tervtől függően más sorokat is zárolna, más sorrendben.
 *
 * Két sor a kapu: a tárhelyé (ki használhatja a helyet) és a cikké (jelzések, feladatok,
 * összerendelés, készlet). Minden író mindkettőt zárolja, ezért a kapuk utáni olvasás végleges.
 */
final readonly class StockLocks implements StockState
{
    public function __construct(
        private LocationRepository $locations,
        private StockRepository $stock,
        private TransferTaskRepository $tasks,
        private NoFitReportRepository $reports,
        private LocationAssignmentRepository $assignments,
        private ItemRepository $items,
    ) {
    }

    /**
     * @param list<int> $ids
     * @return array<int, Location> azonosító szerint
     */
    public function locations(array $ids): array
    {
        $locked = [];
        foreach (self::ordered($ids) as $id) {
            $locked[$id] = $this->locations->lock($id)
                ?? throw new LogicException("A(z) {$id} tárhely nem létezik.");
        }

        return $locked;
    }

    /**
     * A cikkek készletsorai a már zárolt helyeken.
     *
     * @param list<int> $itemIds
     * @param list<int> $locationIds
     */
    public function stock(int $ownerId, array $itemIds, array $locationIds): void
    {
        $ids = [];
        foreach (self::ordered($itemIds) as $itemId) {
            foreach (self::ordered($locationIds) as $locationId) {
                array_push($ids, ...$this->stock->idsAtLocation($ownerId, $itemId, $locationId));
            }
        }
        $this->stockRows($ids);
    }

    /**
     * A cikk összes készletsora, tárhelyzár nélkül. Csak olyan művelet használhatja, amely készletet nem módosít.
     *
     * @return list<StockRow>
     */
    public function allStock(int $ownerId, int $itemId): array
    {
        return $this->stockRows($this->stock->idsForItem($ownerId, $itemId));
    }

    /**
     * @param list<int> $itemIds
     * @return array<int, ItemContext> cikkazonosító szerint
     */
    public function items(int $ownerId, array $itemIds): array
    {
        $itemIds = self::ordered($itemIds);

        $taskIds = [];
        foreach ($itemIds as $itemId) {
            array_push($taskIds, ...$this->tasks->openIdsForItem($ownerId, $itemId));
        }
        foreach (self::ordered($taskIds) as $taskId) {
            $this->tasks->lock($taskId);
        }
        foreach ($itemIds as $itemId) {
            $this->reports->lockOpenForItem($itemId);
        }
        foreach ($itemIds as $itemId) {
            $this->assignments->lockForItem($ownerId, $itemId);
        }
        $items = $this->itemRows($itemIds);
        foreach ($items as $item) {
            if ($item->ownerId !== $ownerId) {
                throw self::itemNotFound();
            }
        }

        // Amíg a cikkek zárjára vártunk, új feladat, jelzés vagy összerendelés jöhetett létre.
        $contexts = [];
        foreach ($items as $itemId => $item) {
            $contexts[$itemId] = new ItemContext(
                $item,
                $this->assignments->lockForItem($ownerId, $itemId),
                $this->reports->lockOpenForItem($itemId),
                $this->tasksById($this->tasks->openIdsForItem($ownerId, $itemId)),
            );
        }

        return $contexts;
    }

    /**
     * Csak a cikksorok, akár több tulajdonosé. Olyan művelethez elég, amely a cikk állapotára épít, de a
     * készletét, feladatait és összerendelését nem érinti; ilyen az avizó befogadása.
     *
     * @param list<int> $itemIds
     * @return array<int, Item> cikkazonosító szerint
     */
    public function itemRows(array $itemIds): array
    {
        $items = [];
        foreach (self::ordered($itemIds) as $itemId) {
            $items[$itemId] = $this->items->lock($itemId) ?? throw self::itemNotFound();
        }

        return $items;
    }

    public function isAssigned(int $locationId): bool
    {
        return $this->assignments->lockExistsForLocation($locationId);
    }

    public function hasStockAt(int $locationId): bool
    {
        return $this->stock->lockExistsAtLocation($locationId);
    }

    /**
     * A már zárolt helyet használó nyitott feladatok, bármelyik tulajdonosé.
     *
     * @return array<int, TransferTask>
     */
    public function openTasksAt(int $locationId): array
    {
        return $this->tasksById($this->tasks->openIdsForLocation($locationId));
    }

    /**
     * @param list<int> $ids
     * @return array<int, TransferTask>
     */
    private function tasksById(array $ids): array
    {
        $tasks = [];
        foreach (self::ordered($ids) as $id) {
            $task = $this->tasks->lock($id);
            if ($task !== null && $task->status->isOpen()) {
                $tasks[$id] = $task;
            }
        }

        return $tasks;
    }

    /**
     * @param list<int> $ids
     * @return list<StockRow>
     */
    private function stockRows(array $ids): array
    {
        $rows = [];
        foreach (self::ordered($ids) as $id) {
            $row = $this->stock->lock($id);
            if ($row !== null) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    private static function itemNotFound(): NotFoundException
    {
        return new NotFoundException(ErrorCode::ItemNotFound, 'A cikk nem található.');
    }

    /**
     * @param list<int> $ids
     * @return list<int>
     */
    private static function ordered(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }
}
