<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

use App\Core\Logger;
use App\Core\TransactionManager;
use App\Domain\Item\ItemRepository;
use App\Domain\Location\LocationAssignmentRepository;
use App\Domain\Location\LocationRepository;
use App\Domain\Shared\AuditLog;
use App\Domain\Stock\NoFitReportRepository;
use App\Domain\Stock\StockLocks;
use App\Domain\Stock\StockRepository;
use App\Domain\Stock\TransferTaskRepository;
use App\Domain\Tenant\OwnerRepository;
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
    ) {
    }

    /** @param array<string, mixed> $config a config/config.php teljes tartalma */
    public static function create(PDO $pdo, #[SensitiveParameter] array $config): self
    {
        $settings = $config['interface'];
        $transactions = new TransactionManager($pdo);
        $files = new InboundFileRepository($pdo);
        $channels = new ChannelRepository($pdo);
        $items = new ItemRepository($pdo);
        $audit = new AuditLog($pdo);
        $storage = new InboundStorage($config['storage_root']);
        $locks = new StockLocks(
            new LocationRepository($pdo),
            new StockRepository($pdo),
            new TransferTaskRepository($pdo),
            new NoFitReportRepository($pdo),
            new LocationAssignmentRepository($pdo),
            $items,
        );
        $processor = new InboundFileProcessor(
            $transactions,
            $files,
            $channels,
            new NoticeImporter($locks, $items, new OwnerRepository($pdo), new NoticeRepository($pdo)),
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
        );
    }
}
