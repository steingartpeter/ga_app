<?php

declare(strict_types=1);

namespace App\Http;

use App\Core\Csrf;
use App\Core\HttpError;
use App\Core\Request;
use App\Core\Response;
use App\Core\Route;
use App\Core\Router;
use App\Core\SessionManager;
use App\Domain\Shared\ErrorCode;
use App\Domain\User\AuthenticationException;
use App\Domain\User\AuthService;
use Throwable;

/**
 * Egy kérés útja: útvonal → munkamenet → várt felhasználó → CSRF → tevékenység feljegyzése → kötelező jelszócsere →
 * jogosultság → vezérlő. A lejárt munkamenet megelőzi a többi hibát, hogy a felület újbóli belépést kérjen, ne az oldal
 * újratöltését.
 */
final readonly class Kernel
{
    public function __construct(
        private Router $router,
        private SessionManager $sessions,
        private AuthService $auth,
        private ErrorResponder $errors,
    ) {
    }

    public function handle(Request $request): Response
    {
        try {
            $response = $this->dispatch($request);
        } catch (Throwable $e) {
            $response = $this->errors->respond($request, $e);
        }

        return $response->secured();
    }

    private function dispatch(Request $request): Response
    {
        [$route, $parameters] = $this->router->match($request->method, $request->path);
        $context = $route->access->isPublic
            ? new Context($request, $parameters, SessionManager::idFrom($request))
            : $this->authenticated($request, $parameters);
        if (!$route->access->isPublic && $request->isApi()) {
            self::assertExpectedUser($route, $context);
        }
        if ($request->changesState()) {
            Csrf::assertValid($request);
        }
        if (!$route->access->isPublic) {
            $this->authorize($route, $context);
        }

        return ($route->handler)($context);
    }

    /** @param array<string, int> $parameters */
    private function authenticated(Request $request, array $parameters): Context
    {
        $id = SessionManager::idFrom($request);
        $session = $id === null ? null : $this->sessions->load($id);
        if ($session === null) {
            throw AuthenticationException::sessionRequired();
        }
        $user = $this->auth->currentUser($session->userId, $session->securityVersion);
        if ($user === null) {
            $this->sessions->destroy($session->id);
            throw AuthenticationException::sessionRequired();
        }

        return new Context($request, $parameters, $id, $session, $user);
    }

    /**
     * A nyitva maradt lap nem kaphat adatot és nem módosíthat annak a nevében, aki közben ugyanebben a böngészőben belépett.
     * A fejléc nem jogosultság: a felhasználót mindig a munkamenet adja, a válasz pedig nem árulja el, ki ő.
     */
    private static function assertExpectedUser(Route $route, Context $context): void
    {
        $expected = $context->request->expectedUserId($route->access->withoutExpectedUser);
        if ($expected !== null && $expected !== $context->user()->user->id) {
            throw new HttpError(
                409,
                ErrorCode::UserChanged,
                'Ebben a böngészőben közben másik felhasználó lépett be. Töltse újra az oldalt.',
            );
        }
    }

    private function authorize(Route $route, Context $context): void
    {
        if (!$context->request->isBackground()) {
            $this->sessions->touch($context->session());
        }
        $current = $context->user();
        if ($current->user->hasTemporaryPassword() && !$route->access->withTemporaryPassword) {
            throw new HttpError(
                403,
                ErrorCode::PasswordChangeRequired,
                'Az ideiglenes jelszót előbb le kell cserélni.',
            );
        }
        if ($route->access->permissions !== []) {
            $current->actor->requireAny(...$route->access->permissions);
        }
    }
}
