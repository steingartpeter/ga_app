<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database;
use PDO;
use RuntimeException;

/** Ellenőrzött kapcsolatok a tesztadatbázishoz. */
final readonly class Environment
{
    /** Gyermektáblától a szülő felé; a szerepkörök, jogosultságok és a schema_migrations megmaradnak. */
    public const array DATA_TABLES = [
        'audit_log', 'outbox_messages', 'count_requests', 'transfer_tasks', 'no_fit_reports',
        'inbound_unknown_goods', 'inbound_receipt_lines',
        'inbound_receipts', 'inbound_lines', 'inbound_packages', 'inbound_invoices', 'inbound_notices',
        'inbound_shipments', 'inbound_file_errors', 'inbound_files', 'interface_remote_files',
        'interface_channel_owners', 'interface_channels',
        'stock_movements', 'stock_operations', 'processed_requests', 'stock', 'location_assignments', 'locations', 'items', 'user_owners', 'user_roles',
        'users', 'owners', 'login_attempts',
    ];

    private function __construct(
        /** A tesztelt szolgáltatás kapcsolata. */
        public PDO $app,
        public StatementHook $hook,
        /** A teszt saját tranzakcióihoz és a zárolási várakozás figyeléséhez. */
        public PDO $control,
        /** Előkészítéshez, takarításhoz és a véglegesített állapot olvasásához. */
        public PDO $admin,
    ) {
    }

    public static function open(): self
    {
        $app = self::connect('app');
        $admin = self::connect('migration');
        $locked = $admin->query("SELECT GET_LOCK(CONCAT('tests:', SHA1(DATABASE())), 0)")->fetchColumn();
        if ((int) $locked !== 1) {
            throw new RuntimeException('Már fut egy tesztfuttatás ezen az adatbázison.');
        }

        return new self($app, StatementHook::attach($app), self::connect('app'), $admin);
    }

    /** @param 'app'|'migration' $section */
    public static function connect(string $section): PDO
    {
        $config = self::config();
        self::assertTestDatabase($config['database'][$section]['name']);
        $pdo = Database::connect($config['database'][$section]);
        self::assertTestDatabase((string) $pdo->query('SELECT DATABASE()')->fetchColumn());

        return $pdo;
    }

    /** @return array<string, mixed> */
    public static function config(): array
    {
        // Beállítás nélkül a config.php a fejlesztői adatbázisra mutatna.
        if ((string) getenv('GA_APP_LOCAL_CONFIG') === '') {
            throw new RuntimeException('Hiányzik a GA_APP_LOCAL_CONFIG környezeti változó.');
        }

        return require __DIR__ . '/../../config/config.php';
    }

    public static function assertTestDatabase(string $name): void
    {
        if (!str_ends_with($name, '_test')) {
            throw new RuntimeException("A(z) „{$name}” nem tesztadatbázis: a nevének _test végűnek kell lennie.");
        }
    }

    public function clean(): void
    {
        $this->hook->after = null;
        $this->hook->errors = [];
        foreach ([$this->app, $this->control, $this->admin] as $pdo) {
            $pdo->exec('ROLLBACK');
        }
        $this->admin->beginTransaction();
        foreach (self::DATA_TABLES as $table) {
            // Önmagára mutató táblánál a hivatkozó sor törlődik előbb.
            $this->admin->exec("DELETE FROM {$table}" . match ($table) {
                'stock_operations', 'inbound_notices' => ' ORDER BY id DESC',
                'inbound_receipts' => ' ORDER BY id',
                default => '',
            });
        }
        $this->admin->exec("DELETE FROM schema_migrations WHERE name LIKE '99%\\_test\\_probe.sql'");
        $this->admin->commit();
    }
}
