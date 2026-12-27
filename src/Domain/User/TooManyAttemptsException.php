<?php

declare(strict_types=1);

namespace App\Domain\User;

use App\Domain\Shared\DomainException;
use App\Domain\Shared\ErrorCode;

/** Túl sok hibás próbálkozás (HTTP 429). Nem árulja el, hogy a név vagy a cím korlátja telt be. */
final class TooManyAttemptsException extends DomainException
{
    public function __construct(public readonly int $retryAfterSeconds)
    {
        parent::__construct(
            ErrorCode::LoginLocked,
            'Túl sok hibás próbálkozás. Próbálja újra legkésőbb 15 perc múlva.',
            ['retry_after_seconds' => $retryAfterSeconds],
        );
    }
}
