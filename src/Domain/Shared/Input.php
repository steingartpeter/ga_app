<?php

declare(strict_types=1);

namespace App\Domain\Shared;

use Normalizer;

/** Bemeneti értékek egységes alakja és ellenőrzése. */
final class Input
{
    /** Az előjeles INT oszlopok felső határa. */
    private const int MAX_INTEGER = 2_147_483_647;

    /** Vonalkód, cikkszám és más egysoros szöveg. */
    public static function text(string $value, string $label, int $maxLength = 64): string
    {
        // Az érvénytelen UTF-8 bemenetre a normalizálás false értéket ad.
        $normalized = Normalizer::normalize($value, Normalizer::FORM_C);
        $text = $normalized === false ? '' : mb_trim($normalized, encoding: 'UTF-8');
        if ($text === '') {
            throw new ValidationException(ErrorCode::InvalidInput, "{$label}: hiányzó vagy hibás érték.");
        }
        if (preg_match('/\p{Cc}/u', $text) === 1) {
            throw new ValidationException(ErrorCode::InvalidInput, "{$label}: nem megengedett karaktert tartalmaz.");
        }
        self::assertLength($text, $label, $maxLength);

        return $text;
    }

    public static function itemNumber(string $value): string
    {
        $upper = mb_strtoupper(self::text($value, 'Cikkszám'), 'UTF-8');
        // A nagybetűsítés hosszabbíthat, például ß → SS.
        self::assertLength($upper, 'Cikkszám', 64);

        return $upper;
    }

    public static function assertQuantity(int $quantity): void
    {
        if ($quantity < 1 || $quantity > self::MAX_INTEGER) {
            throw new ValidationException(ErrorCode::InvalidInput, 'A mennyiség csak pozitív egész darabszám lehet.');
        }
    }

    public static function assertPositive(int $value, string $label): void
    {
        if ($value < 1 || $value > self::MAX_INTEGER) {
            throw new ValidationException(ErrorCode::InvalidInput, "{$label}: csak pozitív egész szám lehet.");
        }
    }

    public static function assertAtMost(int $value, int $max, string $label): void
    {
        if ($value > $max) {
            $limit = number_format($max, 0, ',', ' ');
            throw new ValidationException(ErrorCode::InvalidInput, "{$label}: legfeljebb {$limit} lehet.");
        }
    }

    private static function assertLength(string $text, string $label, int $maxLength): void
    {
        if (mb_strlen($text, 'UTF-8') > $maxLength) {
            throw new ValidationException(ErrorCode::InvalidInput, "{$label}: legfeljebb {$maxLength} karakter lehet.");
        }
    }
}
