<?php

declare(strict_types=1);

namespace App\Domain\Stock;

use App\Domain\Item\Item;
use App\Domain\Location\LocationAssignment;

/** Egy cikk zárolt állapota: a cikk zárolásától a tranzakció végéig más művelet nem változtathatja. */
final readonly class ItemContext
{
    /** @param array<int, TransferTask> $openTasks azonosító szerint */
    public function __construct(
        public Item $item,
        public ?LocationAssignment $assignment,
        public ?NoFitReport $openReport,
        public array $openTasks,
    ) {
    }

    public function openFullTransfer(): ?TransferTask
    {
        return array_find($this->openTasks, static fn (TransferTask $t): bool => $t->type === TaskType::Full);
    }

    /** A nyitott zárolások által lefoglalt mennyiség a helyen; ezt rendelés nem oldhatja fel. */
    public function reservedByBlocking(int $locationId): int
    {
        $reserved = 0;
        foreach ($this->openTasks as $task) {
            if ($task->type === TaskType::Block && $task->sourceLocationId === $locationId) {
                $reserved += $task->quantity;
            }
        }

        return $reserved;
    }
}
