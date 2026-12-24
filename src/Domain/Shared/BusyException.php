<?php

declare(strict_types=1);

namespace App\Domain\Shared;

use Throwable;

/** Minden próbálkozás zárolási ütközésbe futott; semmi nem könyvelődött (HTTP 503). */
final class BusyException extends DomainException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct(
            ErrorCode::Busy,
            'A művelet egy másik művelettel ütközött, nem történt könyvelés. Próbálja újra.',
            previous: $previous,
        );
    }
}
