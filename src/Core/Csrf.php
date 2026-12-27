<?php

declare(strict_types=1);

namespace App\Core;

use App\Domain\Shared\ErrorCode;
use SensitiveParameter;

/**
 * A token a süti azonosítójából számolt kulcsolt lenyomat, ezért külön tárolni nem kell, belépés előtt is működik, és az
 * azonosítóval együtt cserélődik. A lejárt munkamenet oldalán lévő token az újbóli belépéshez még jó.
 */
final class Csrf
{
    public static function token(#[SensitiveParameter] string $sessionId): string
    {
        return hash_hmac('sha256', 'csrf', $sessionId);
    }

    public static function assertValid(Request $request): void
    {
        $id = SessionManager::idFrom($request);
        if ($id === null || !hash_equals(self::token($id), $request->header('X-CSRF-Token'))) {
            throw new HttpError(
                403,
                ErrorCode::CsrfInvalid,
                'A kérés biztonsági azonosítója hiányzik vagy lejárt. Töltse újra az oldalt.',
            );
        }
    }
}
