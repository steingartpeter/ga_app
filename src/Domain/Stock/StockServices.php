<?php

declare(strict_types=1);

namespace App\Domain\Stock;

use App\Core\TransactionManager;
use App\Domain\Item\ItemOwners;
use App\Domain\Item\ItemRepository;
use App\Domain\Item\ItemService;
use App\Domain\Location\LocationAssignmentRepository;
use App\Domain\Location\LocationRepository;
use App\Domain\Shared\AuditLog;
use App\Domain\Shared\RequestExecutor;
use App\Domain\Shared\RequestRepository;
use App\Domain\Stock\Gateway\InboundGateway;
use App\Domain\Stock\Gateway\InventoryGateway;
use App\Domain\Stock\Gateway\OrderGateway;
use App\Domain\Stock\Gateway\PickingGateway;
use App\Domain\Tenant\OwnerRepository;
use PDO;

/** A készletmodul bekötése egy adatbázis-kapcsolatra. */
final readonly class StockServices
{
    private function __construct(
        public StockMovementService $movements,
        public ItemService $items,
        public StockOverview $overview,
        public ItemOwners $itemOwners,
    ) {
    }

    public static function create(
        PDO $pdo,
        PickingGateway $picking,
        OrderGateway $orders,
        InboundGateway $inbound,
        InventoryGateway $inventory,
    ): self {
        $transactions = new TransactionManager($pdo);
        $stock = new StockRepository($pdo);
        $tasks = new TransferTaskRepository($pdo);
        $reports = new NoFitReportRepository($pdo);
        $locations = new LocationRepository($pdo);
        $assignments = new LocationAssignmentRepository($pdo);
        $items = new ItemRepository($pdo);
        $owners = new OwnerRepository($pdo);
        $audit = new AuditLog($pdo);
        $locks = new StockLocks($locations, $stock, $tasks, $reports, $assignments, $items);
        $codes = new ScannedCodes($locations, $items);
        $reads = new StockReads($stock, $tasks, $reports, $assignments);
        $queries = new StockQueryRepository($pdo);
        $readRules = new StockRules($reads, $stock, $locations, $items);
        $closureCheck = new ItemClosureCheck($locks, $locations, $picking, $orders, $inbound, $inventory);

        return new self(
            new StockMovementService(
                new RequestExecutor($transactions, new RequestRepository($pdo)),
                $locks,
                new StockRules($locks, $stock, $locations, $items),
                new StockLedger($stock, new OperationRepository($pdo), $locations, $assignments),
                $closureCheck,
                $stock,
                $tasks,
                $reports,
                new CountRequestRepository($pdo),
                $locations,
                $assignments,
                $items,
                $owners,
                $audit,
                $picking,
                $orders,
                $inbound,
                new PackageItemFinder($items, $inbound),
                $codes,
            ),
            new ItemService($transactions, $items, $owners, $locks, $closureCheck, $audit),
            new StockOverview(
                $queries,
                $reads,
                $readRules,
                new UsableLocations($queries, $readRules),
                $codes,
                $stock,
                $locations,
                $picking,
            ),
            new ItemOwners($owners),
        );
    }
}
