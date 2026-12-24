<?php

declare(strict_types=1);

namespace App\Domain\Stock;

use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\ValidationException;

/** Bizonylathivatkozás: a kiváltó rekord típusa és azonosítója. */
final readonly class Reference
{
    public function __construct(
        public string $type,
        public int $id,
    ) {
        if (preg_match('/\A[A-Z][A-Z0-9_]{0,31}\z/', $type) !== 1 || $id < 1) {
            throw new ValidationException(ErrorCode::InvalidInput, 'Hibás bizonylathivatkozás.');
        }
    }
}
