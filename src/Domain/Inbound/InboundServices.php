<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

use App\Core\Logger;
use App\Core\TransactionManager;
use App\Domain\Item\ItemRepository;
use App\Domain\Location\LocationAssignmentRepository;
use App\Domain\Location\LocationRepository;
use App\Domain\Shared\AuditLog;
use App\Domain\Shared\RequestExecutor;
use App\Domain\Shared\RequestRepository;
use App\Domain\Stock\Gateway\InboundGateway;
use App\Domain\Stock\NoFitReportRepository;
use App\Domain\Stock\PackageItemFinder;
use App\Domain\Stock\ReceiptTargets;
use App\Domain\Stock\ScannedCodes;
use App\Domain\Stock\StockLocks;
use App\Domain\Stock\StockQueryRepository;
use App\Domain\Stock\StockReads;
use App\Domain\Stock\StockRepository;
use App\Domain\Stock\StockRules;
use App\Domain\Stock\TransferTaskRepository;
use App\Domain\Stock\UsableLocations;
use App\Domain\Tenant\OwnerRepository;
use App\Interface\Outbox\OutboxRepository;
use App\Interface\Parser\ColliListParser;
use App\Interface\Storage\InboundStorage;
use App\Interface\Transport\SecretStore;
use App\Interface\Transport\TransportFactory;
use PDO;
use SensitiveParameter;

/** A beérkeztetési modul bekötése egy adatbázis-kapcsolatra. */
final readonly class InboundServices
{
    private function __construct(
        public InboundImport $import,
        public InboundFileProcessor $processor,
        public InboundFileService $files,
        public ReceivingService $receiving,
        public NoticeService $notices,
        public InboundOverview $overview,
    ) {
    }

    /** A készletmodul csatlakozási pontja; a StockServices::create() paramétere. */
    public static function stockGateway(PDO $pdo): InboundGateway
    {
        return new ReceiptGateway(new NoticeRepository($pdo), new ReceiptRepository($pdo));
    }

    /** @param array<string, mixed> $config a config/config.php teljes tartalma */
    public static function create(PDO $pdo, #[SensitiveParameter] array $config): self
    {
        $settings = $config['interface'];
        $transactions = new TransactionManager($pdo);
        $files = new InboundFileRepository($pdo);
        $channels = new ChannelRepository($pdo);
        $items = new ItemRepository($pdo);
        $owners = new OwnerRepository($pdo);
        $audit = new AuditLog($pdo);
        $notices = new NoticeRepository($pdo);
        $receipts = new ReceiptRepository($pdo);
        $countPending = new CountPendingParts($receipts);
        $unknownGoods = new UnknownGoodsRepository($pdo);
        $requests = new RequestExecutor($transactions, new RequestRepository($pdo));
        $noticeLocks = new NoticeLocks($notices);
        $transitions = new NoticeTransitions(
            $notices,
            new ReceiptFeedback($receipts, $countPending, new OutboxRepository($pdo)),
            $audit,
        );
        $storage = new InboundStorage($config['storage_root']);
        $locations = new LocationRepository($pdo);
        $assignments = new LocationAssignmentRepository($pdo);
        $stock = new StockRepository($pdo);
        $tasks = new TransferTaskRepository($pdo);
        $noFitReports = new NoFitReportRepository($pdo);
        $locks = new StockLocks($locations, $stock, $tasks, $noFitReports, $assignments, $items);
        $reads = new StockReads($stock, $tasks, $noFitReports, $assignments);
        $stockQueries = new StockQueryRepository($pdo);
        $stockRules = new StockRules($reads, $stock, $locations, $items);
        $processor = new InboundFileProcessor(
            $transactions,
            $files,
            $channels,
            new NoticeImporter($locks, $items, $owners, $notices),
            new ColliListParser($settings['max_file_bytes'], $settings['max_file_lines']),
            $storage,
        );
        $receiver = new InboundFileReceiver(
            $transactions,
            new TransportFactory(new SecretStore($settings['secrets']), $settings['local_root']),
            $storage,
            $files,
            new RemoteFileRepository($pdo),
            $audit,
            $settings['max_download_bytes'],
            $settings['max_files_per_channel'],
            $settings['max_seconds_per_channel'],
        );

        return new self(
            new InboundImport(
                $channels,
                $receiver,
                $processor,
                $files,
                $storage,
                new Logger($config['storage_root'] . '/logs', 'import'),
            ),
            $processor,
            new InboundFileService($transactions, $files, $audit),
            new ReceivingService(
                $requests,
                $notices,
                $noticeLocks,
                $transitions,
                $receipts,
                $unknownGoods,
                $noFitReports,
                new ScannedCodes($locations, $items),
                $locks,
                $audit,
            ),
            new NoticeService(
                $requests,
                $notices,
                $noticeLocks,
                $transitions,
                $receipts,
                $unknownGoods,
                $noFitReports,
                $locks,
                $items,
                $owners,
                $audit,
            ),
            new InboundOverview(
                new InboundQueryRepository($pdo),
                $countPending,
                $items,
                $notices,
                new PackageItemFinder($items, self::stockGateway($pdo)),
                new ReceiptTargets(
                    $stockQueries,
                    $reads,
                    $stockRules,
                    new UsableLocations($stockQueries, $stockRules),
                    $locations,
                ),
                $owners,
            ),
        );
    }
}
