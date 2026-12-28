<?php

declare(strict_types=1);

namespace App\Domain\Stock;

use App\Domain\Shared\ConflictException;

/** A lekérdezésekben megjelenő akadály: a könyvelés szabálya mondja ki, azonos kóddal, szöveggel és részletekkel. */
final class Obstacle
{
    /**
     * @param callable(): mixed $check
     * @return array{code: string, message: string, details: object}|null az első akadály
     */
    public static function of(callable $check): ?array
    {
        try {
            $check();
        } catch (ConflictException $e) {
            return [
                'code' => $e->errorCode->value,
                'message' => $e->getMessage(),
                // Üresen is objektum, nem lista.
                'details' => (object) $e->details,
            ];
        }

        return null;
    }
}
