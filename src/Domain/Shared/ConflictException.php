<?php

declare(strict_types=1);

namespace App\Domain\Shared;

/** A kérés a jelenlegi állapotban nem hajtható végre (HTTP 409). */
final class ConflictException extends DomainException
{
}
