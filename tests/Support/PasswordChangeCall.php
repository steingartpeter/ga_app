<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\User\UserServices;
use PDO;

/** Saját jelszócsere külön folyamatban, a megadott változatszámú munkamenetből. */
final readonly class PasswordChangeCall implements DatabaseCall
{
    public function __construct(
        private int $userId,
        private int $securityVersion,
        private string $currentPassword,
        private string $newPassword,
    ) {
    }

    public function run(PDO $pdo): int
    {
        $auth = UserServices::create($pdo, Environment::config(), hasher: new CountingHasher($pdo))->auth;

        return $auth->changePassword(
            $auth->currentUser($this->userId, $this->securityVersion),
            $this->currentPassword,
            $this->newPassword,
            '192.0.2.1',
        );
    }
}
