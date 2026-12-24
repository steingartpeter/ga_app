<?php

declare(strict_types=1);

namespace App\Domain\Shared;

/** A rekord nem létezik, vagy a hívó számára nem látható (HTTP 404). */
final class NotFoundException extends DomainException
{
}
