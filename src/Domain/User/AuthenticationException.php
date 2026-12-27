<?php

declare(strict_types=1);

namespace App\Domain\User;

use App\Domain\Shared\DomainException;
use App\Domain\Shared\ErrorCode;

/** Nincs érvényes belépés (HTTP 401). */
final class AuthenticationException extends DomainException
{
    /** Hibás név, hibás jelszó, inaktív fiók és lejárt ideiglenes jelszó: szándékosan azonos válasz. */
    public static function loginFailed(): self
    {
        return new self(ErrorCode::LoginFailed, 'Hibás felhasználónév vagy jelszó.');
    }

    public static function sessionRequired(): self
    {
        return new self(ErrorCode::Unauthenticated, 'A művelethez be kell jelentkezni.');
    }
}
