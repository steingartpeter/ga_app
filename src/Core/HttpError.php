<?php

declare(strict_types=1);

namespace App\Core;

use App\Domain\Shared\ErrorCode;
use RuntimeException;

/** A HTTP-réteg saját hibája; az üzenete megmutatható a felhasználónak. */
final class HttpError extends RuntimeException
{
    /** @param array<string, string> $headers */
    public function __construct(
        public readonly int $status,
        public readonly ErrorCode $errorCode,
        string $message,
        public readonly array $headers = [],
    ) {
        parent::__construct($message);
    }
}
