<?php

declare(strict_types=1);

namespace App\Http;

use App\Core\Csrf;
use App\Core\Request;
use App\Core\Session;
use App\Domain\User\AuthenticationException;
use App\Domain\User\CurrentUser;
use SensitiveParameter;

/** Egy már ellenőrzött kérés a vezérlőknek. */
final readonly class Context
{
    /** @param array<string, int> $parameters az útvonal azonosítói */
    public function __construct(
        public Request $request,
        public array $parameters,
        /** A süti azonosítója; bejelentkezés előtt is lehet, ha a látogató megnyitotta a belépőoldalt. */
        #[SensitiveParameter] public ?string $cookieId,
        private ?Session $session = null,
        private ?CurrentUser $user = null,
    ) {
    }

    public function user(): CurrentUser
    {
        return $this->user ?? throw AuthenticationException::sessionRequired();
    }

    public function session(): Session
    {
        return $this->session ?? throw AuthenticationException::sessionRequired();
    }

    public function csrfToken(): string
    {
        return $this->cookieId === null ? '' : Csrf::token($this->cookieId);
    }
}
