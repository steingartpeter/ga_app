<?php

declare(strict_types=1);

namespace App\Domain\Shared;

/** Hiányzó jogosultság (HTTP 403). */
final class ForbiddenException extends DomainException
{
    public function __construct()
    {
        parent::__construct(ErrorCode::Forbidden, 'Nincs jogosultsága ehhez a művelethez.');
    }
}
