<?php

declare(strict_types=1);

namespace App\Domain\Shared;

/** Egy lista lapja. */
final readonly class Page
{
    private const int MAX_SIZE = 200;
    private const int MAX_NUMBER = 100_000;

    public function __construct(public int $number = 1, public int $size = 50)
    {
        if ($number < 1 || $number > self::MAX_NUMBER || $size < 1 || $size > self::MAX_SIZE) {
            throw new ValidationException(ErrorCode::InvalidInput, 'Hibás lapszám vagy lapméret.');
        }
    }

    public function offset(): int
    {
        return ($this->number - 1) * $this->size;
    }
}
