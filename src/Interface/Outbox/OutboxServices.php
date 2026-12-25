<?php

declare(strict_types=1);

namespace App\Interface\Outbox;

use App\Core\Logger;
use App\Core\TransactionManager;
use App\Domain\Shared\AuditLog;
use App\Interface\Transport\SecretStore;
use App\Interface\Transport\TransportFactory;
use PDO;
use SensitiveParameter;

/** A kimenő küldések bekötése egy adatbázis-kapcsolatra. */
final readonly class OutboxServices
{
    private function __construct(public OutboxSender $sender, public OutboxService $messages)
    {
    }

    /** @param array<string, mixed> $config a config/config.php teljes tartalma */
    public static function create(PDO $pdo, #[SensitiveParameter] array $config): self
    {
        $settings = $config['interface'];
        $transactions = new TransactionManager($pdo);
        $messages = new OutboxRepository($pdo);

        return new self(
            new OutboxSender(
                $transactions,
                $messages,
                new TransportFactory(new SecretStore($settings['secrets']), $settings['local_root']),
                new Logger($config['storage_root'] . '/logs', 'outbox'),
                $settings['outbox_max_attempts'],
                $settings['outbox_retry_seconds'],
                $settings['outbox_max_retry_seconds'],
                $settings['max_files_per_channel'],
                $settings['max_seconds_per_channel'],
            ),
            new OutboxService($transactions, $messages, new AuditLog($pdo)),
        );
    }
}
