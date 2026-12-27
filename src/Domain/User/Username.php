<?php

declare(strict_types=1);

namespace App\Domain\User;

use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\ValidationException;
use Normalizer;

/**
 * A felhasználónév egységes, kisbetűs alakja. Csak ékezet nélküli latin betű, számjegy, pont, kötőjel és aláhúzás lehet
 * benne: az adatbázis egyenlőnek veszi például a teljes szélességű betűt a rendessel, így egy fióknak több, külön
 * számolt belépési zárolása lehetne.
 */
final class Username
{
    private const string PATTERN = '/\A[a-z0-9][a-z0-9._-]{2,63}\z/';

    /** Belépéskor: bármilyen szöveget elfogad, mert a hibás név válasza sem térhet el. */
    public static function normalize(string $value): string
    {
        $normalized = Normalizer::normalize($value, Normalizer::FORM_C);

        return $normalized === false ? '' : mb_strtolower(mb_trim($normalized, encoding: 'UTF-8'), 'UTF-8');
    }

    public static function isValid(string $normalized): bool
    {
        return preg_match(self::PATTERN, $normalized) === 1;
    }

    /** Felvételkor. */
    public static function from(string $value): string
    {
        $username = self::normalize($value);
        if (!self::isValid($username)) {
            throw new ValidationException(
                ErrorCode::InvalidInput,
                'Felhasználónév: 3–64 karakter, ékezet nélküli betű, számjegy, pont, kötőjel vagy aláhúzás lehet, '
                . 'és betűvel vagy számjeggyel kezdődik.',
                ['field' => 'username'],
            );
        }

        return $username;
    }
}
