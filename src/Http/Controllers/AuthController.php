<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Csrf;
use App\Core\Response;
use App\Core\Session;
use App\Core\SessionManager;
use App\Core\Surface;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\ValidationException;
use App\Domain\User\AuthService;
use App\Domain\User\CurrentUser;
use App\Domain\User\Permission;
use App\Http\Context;
use App\Http\ReturnPath;

final readonly class AuthController
{
    /** @param list<string> $trustedProxies */
    public function __construct(
        private AuthService $auth,
        private SessionManager $sessions,
        private ReturnPath $returnPath,
        private array $trustedProxies,
    ) {
    }

    public function login(Context $context): Response
    {
        $request = $context->request;
        $surface = Surface::tryFrom($request->string('surface'))
            ?? throw new ValidationException(ErrorCode::InvalidInput, 'Ismeretlen felület.', ['field' => 'surface']);
        $returnTo = $request->optionalString('return_to');
        $user = $this->auth->login(
            $request->string('username'),
            $request->string('password'),
            $request->clientAddress($this->trustedProxies),
        );
        $session = $this->sessions->start($user->user->id, $user->user->securityVersion, $surface, $context->cookieId);
        $target = $this->target($returnTo, $surface);

        return Response::data([
            'user_id' => $user->user->id,
            'redirect' => $user->user->hasTemporaryPassword()
                ? $surface->passwordPath() . '?return=' . rawurlencode($target)
                : $target,
            'password_change_required' => $user->user->hasTemporaryPassword(),
            'csrf_token' => Csrf::token($session->id),
        ])->with(SessionManager::cookie($session->id));
    }

    public function logout(Context $context): Response
    {
        // A munkamenet akkor is megszűnik, ha a naplózás nem sikerül.
        $session = $context->session();
        $this->sessions->destroy($session->id);
        $this->auth->logout($context->user());

        return Response::data(['redirect' => $session->surface->loginPath()])->with(SessionManager::expiredCookie());
    }

    public function changePassword(Context $context): Response
    {
        $request = $context->request;
        $returnTo = $request->optionalString('return_to');
        $version = $this->auth->changePassword(
            $context->user(),
            $request->string('current_password'),
            $request->string('new_password'),
            $request->clientAddress($this->trustedProxies),
        );
        $session = $this->sessions->renew($context->session(), $version);

        return Response::data([
            'redirect' => $this->target($returnTo, $session->surface),
            'csrf_token' => Csrf::token($session->id),
        ])->with(SessionManager::cookie($session->id));
    }

    public function session(Context $context): Response
    {
        return Response::data(self::describe($context->user(), $context->session()) + [
            'csrf_token' => $context->csrfToken(),
        ]);
    }

    /** @return array<string, mixed> */
    private static function describe(CurrentUser $current, Session $session): array
    {
        return [
            'user' => [
                'id' => $current->user->id,
                'username' => $current->user->username,
                'display_name' => $current->user->displayName,
            ],
            'surface' => $session->surface->value,
            'permissions' => array_values(array_map(
                static fn (Permission $permission): string => $permission->value,
                array_filter(Permission::cases(), $current->actor->can(...)),
            )),
        ];
    }

    private function target(?string $returnTo, Surface $surface): string
    {
        return $this->returnPath->accepted($returnTo) ?? $surface->home();
    }
}
