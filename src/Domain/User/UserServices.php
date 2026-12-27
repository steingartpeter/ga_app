<?php

declare(strict_types=1);

namespace App\Domain\User;

use App\Core\Clock;
use App\Core\SystemClock;
use App\Core\TransactionManager;
use App\Domain\Shared\AuditLog;
use PDO;
use RuntimeException;
use SensitiveParameter;

/** A felhasználói modul bekötése egy adatbázis-kapcsolatra. */
final readonly class UserServices
{
    private function __construct(
        public AuthService $auth,
        public UserService $users,
        public UserOverview $overview,
        public AdminBootstrap $bootstrap,
    ) {
    }

    /** @param array<string, mixed> $config */
    public static function create(
        PDO $pdo,
        #[SensitiveParameter] array $config,
        Clock $clock = new SystemClock(),
        ?PasswordHasher $hasher = null,
    ): self {
        $secret = $config['database']['app']['password'];
        if ($secret === '') {
            throw new RuntimeException(
                'Az alkalmazás adatbázis-felhasználójának jelszó kell: a belépési számlálók titkos kulcsa ebből készül. '
                . 'Töltse ki a config/local.php database.app.password értékét.',
            );
        }
        $hasher ??= new BcryptHasher($config['security']['password_cost']);
        $transactions = new TransactionManager($pdo);
        $users = new UserRepository($pdo);
        $audit = new AuditLog($pdo);
        $throttle = new LoginThrottle(
            $transactions,
            new LoginAttemptRepository($pdo),
            $clock,
            // Külön beállítás nélküli titok: az adatbázis tartalmából önmagában a lenyomatok nem fejthetők vissza.
            hash_hkdf('sha256', $secret, info: 'login-attempts'),
        );
        $rules = new UserRules($users);
        $accounts = new AccountWriter($users, $throttle, $audit, $clock);

        return new self(
            new AuthService(
                $transactions,
                $users,
                $throttle,
                $hasher,
                new PasswordPolicy(__DIR__ . '/common_passwords.txt'),
                $audit,
                $clock,
            ),
            new UserService($transactions, $users, $rules, $accounts, $throttle, $hasher, $audit),
            new UserOverview($users, $throttle),
            new AdminBootstrap($transactions, $users, $rules, $accounts, $hasher),
        );
    }
}
