<?php

declare(strict_types=1);

namespace App\Domain\Shared;

use RuntimeException;

/** Belső jelzés: a request_id már foglalt, ezért a tranzakció visszagördül, és az eredeti válasz olvasandó. */
final class DuplicateRequest extends RuntimeException
{
}
