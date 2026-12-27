<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\User\AuthenticationException;
use App\Domain\User\TooManyAttemptsException;
use App\Domain\User\UserServices;
use PDO;

/** Egy belépési kísérlet külön folyamatban. */
final readonly class LoginCall implements DatabaseCall
{
    public function __construct(private string $username, private string $password, private string $address = '192.0.2.1')
    {
    }

    /** @return array{string, int} eredmény és a lefutott jelszóellenőrzések száma */
    public function run(PDO $pdo): array
    {
        $hasher = new CountingHasher($pdo);
        $auth = UserServices::create($pdo, Environment::config(), hasher: $hasher)->auth;
        try {
            $auth->login($this->username, $this->password, $this->address);
            $result = 'ok';
        } catch (AuthenticationException) {
            $result = 'hibás';
        } catch (TooManyAttemptsException) {
            $result = 'zárolt';
        }

        return [$result, $hasher->verified];
    }
}
