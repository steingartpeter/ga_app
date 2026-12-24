<?php

declare(strict_types=1);

namespace App\Domain\Shared;

use RuntimeException;
use Throwable;

/** A felhasználónak megmutatható üzleti hiba. A leszármazott típusa a HTTP-státuszt határozza meg. */
abstract class DomainException extends RuntimeException
{
    /** @param array<string, mixed> $details a felületnek szánt kiegészítő adatok */
    public function __construct(
        public readonly ErrorCode $errorCode,
        string $message,
        public readonly array $details = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
