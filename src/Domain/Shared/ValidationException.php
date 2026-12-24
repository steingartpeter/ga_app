<?php

declare(strict_types=1);

namespace App\Domain\Shared;

/** Hibás bemenet (HTTP 422). */
final class ValidationException extends DomainException
{
}
