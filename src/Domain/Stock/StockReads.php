<?php

declare(strict_types=1);

namespace App\Domain\Stock;

use App\Domain\Item\Item;
use App\Domain\Location\LocationAssignmentRepository;

/**
 * A szabályok zárolás nélküli olvasója a lekérdezésekhez. Az eredménye csak tájékoztat, a következő pillanatban elavulhat;
 * könyveléshez a StockLocks kell.
 */
final readonly class StockReads implements StockState
{
    public function __construct(
        private StockRepository $stock,
        private TransferTaskRepository $tasks,
        private NoFitReportRepository $reports,
        private LocationAssignmentRepository $assignments,
    ) {
    }

    public function item(Item $item): ItemContext
    {
        return $this->items([$item])[$item->id];
    }

    /** A lekérdezések száma nem függ a cikkekétől. @param list<Item> $items @return array<int, ItemContext> cikk szerint */
    public function items(array $items): array
    {
        $ids = array_map(static fn (Item $item): int => $item->id, $items);
        $assignments = array_column($this->assignments->findForItems($ids), null, 'itemId');
        $reports = array_column($this->reports->findOpenForItems($ids), null, 'itemId');
        $tasks = [];
        foreach ($this->tasks->findOpenForItems($ids) as $task) {
            $tasks[$task->itemId][$task->id] = $task;
        }
        $contexts = [];
        foreach ($items as $item) {
            $contexts[$item->id] = new ItemContext(
                $item,
                $assignments[$item->id] ?? null,
                $reports[$item->id] ?? null,
                $tasks[$item->id] ?? [],
            );
        }

        return $contexts;
    }

    public function openTasksAt(int $locationId): array
    {
        return array_column($this->tasks->findOpenForLocation($locationId), null, 'id');
    }

    public function isAssigned(int $locationId): bool
    {
        return $this->assignments->existsForLocation($locationId);
    }

    public function hasStockAt(int $locationId): bool
    {
        return $this->stock->existsAtLocation($locationId);
    }
}
