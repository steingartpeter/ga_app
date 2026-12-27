<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\User\BcryptHasher;
use App\Domain\User\PasswordHasher;
use PDO;

/** Olcsó, valódi lenyomat; számolja az ellenőrzéseket, és megköveteli, hogy közben ne legyen nyitott tranzakció. */
final class CountingHasher implements PasswordHasher
{
    public int $verified = 0;
    private readonly BcryptHasher $hasher;

    public function __construct(private readonly PDO $pdo, int $cost = 4)
    {
        $this->hasher = new BcryptHasher($cost);
    }

    public function hash(string $password): string
    {
        Assert::true(!$this->pdo->inTransaction(), 'A jelszólenyomat tranzakció közben készült.');

        return $this->hasher->hash($password);
    }

    public function verify(string $password, ?string $hash): bool
    {
        Assert::true(!$this->pdo->inTransaction(), 'A jelszóellenőrzés tranzakció közben futott.');
        $this->verified++;

        return $this->hasher->verify($password, $hash);
    }

    public function needsRehash(string $hash): bool
    {
        return $this->hasher->needsRehash($hash);
    }
}
