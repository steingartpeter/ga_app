<?php

declare(strict_types=1);

namespace App\Domain\User;

use SensitiveParameter;

final readonly class BcryptHasher implements PasswordHasher
{
    /** Létező jelszóhoz nem tartozó, szabályos só és lenyomat; a költség elé kerül. */
    private const string DUMMY = 'yQ4mZtV8rL1sWc6HdNf0Oe7bKx2JgPuAiT5EoCvRlXq9MhSnDwBzG';

    public function __construct(private int $cost)
    {
    }

    public function hash(#[SensitiveParameter] string $password): string
    {
        return password_hash(PasswordPolicy::normalize($password), PASSWORD_BCRYPT, ['cost' => $this->cost]);
    }

    public function verify(#[SensitiveParameter] string $password, #[SensitiveParameter] ?string $hash): bool
    {
        $password = PasswordPolicy::normalize($password);
        $matches = password_verify($password, $hash ?? sprintf('$2y$%02d$%s', $this->cost, self::DUMMY));

        // A bcrypt a 72 bájt utáni részt és a nulla bájtot követőket nem veszi figyelembe.
        return $matches && $hash !== null
            && strlen($password) <= PasswordPolicy::MAX_BYTES && !str_contains($password, "\0");
    }

    public function needsRehash(#[SensitiveParameter] string $hash): bool
    {
        // A password_needs_rehash() a költség csökkentésekor is cserét kérne; a lenyomat nem gyengülhet.
        return password_needs_rehash($hash, PASSWORD_BCRYPT, ['cost' => $this->cost])
            && (password_get_info($hash)['options']['cost'] ?? 0) < $this->cost;
    }
}
