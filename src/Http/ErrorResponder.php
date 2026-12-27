<?php

declare(strict_types=1);

namespace App\Http;

use App\Core\HttpError;
use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Core\Surface;
use App\Core\View;
use App\Domain\Shared\BusyException;
use App\Domain\Shared\ConflictException;
use App\Domain\Shared\DomainException;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\ForbiddenException;
use App\Domain\Shared\NotFoundException;
use App\Domain\Shared\ValidationException;
use App\Domain\User\AuthenticationException;
use App\Domain\User\TooManyAttemptsException;
use Throwable;

/** Kivételből válasz: az /api/ címeken JSON, máshol oldal vagy átirányítás. */
final readonly class ErrorResponder
{
    /** @param Logger|null $logger NULL: a beállítás sem olvasható, a hiba a PHP saját naplójába kerül */
    public function __construct(private View $view, private ?Logger $logger)
    {
    }

    public function respond(Request $request, Throwable $e): Response
    {
        return match (true) {
            $e instanceof HttpError => $this->answer($request, $e->status, $e->errorCode, $e->getMessage())
                ->with($e->headers),
            $e instanceof TooManyAttemptsException => $this->answer(
                $request,
                429,
                $e->errorCode,
                $e->getMessage(),
                $e->details,
            )->with(['Retry-After' => (string) $e->retryAfterSeconds]),
            $e instanceof DomainException => $this->answer(
                $request,
                self::status($e),
                $e->errorCode,
                $e->getMessage(),
                $e->details,
            ),
            default => $this->unexpected($request, $e),
        };
    }

    /** @param array<string, mixed> $details */
    private function answer(
        Request $request,
        int $status,
        ErrorCode $code,
        string $message,
        array $details = [],
    ): Response {
        if ($request->isApi()) {
            return Response::json([
                'error' => ['code' => $code->value, 'message' => $message]
                    + ($details === [] ? [] : ['details' => $details]),
            ], $status);
        }
        $surface = $request->isMobile() ? Surface::Mobile : Surface::Desktop;
        $target = match ($code) {
            ErrorCode::Unauthenticated => $surface->loginPath(),
            ErrorCode::PasswordChangeRequired => $surface->passwordPath(),
            default => null,
        };
        if ($target !== null) {
            return Response::redirect(
                $target . ($request->path === $surface->home() ? '' : '?return=' . rawurlencode($request->path)),
            );
        }

        return Response::html(
            $this->view->page('error', 'Hiba', ['message' => $message, 'home' => $surface->home()]),
            $status,
        );
    }

    /** A felhasználó csak a hibaazonosítót kapja meg; ezzel kereshető ki a részlet a naplóból. */
    private function unexpected(Request $request, Throwable $e): Response
    {
        $id = bin2hex(random_bytes(6));
        try {
            // Hívási verem nem kerül a naplóba: a paraméterek között jelszó is lehetne.
            $this->logger?->error($e->getMessage(), [
                'error_id' => $id,
                'exception' => $e::class,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'method' => $request->method,
                'path' => $request->path,
            ]);
            $logged = $this->logger !== null;
        } catch (Throwable) {
            $logged = false;
        }
        if (!$logged) {
            error_log("ga_app {$id}: " . $e::class . ': ' . $e->getMessage());
        }

        $message = 'Váratlan hiba történt. Ha megismétlődik, adja meg a hibaazonosítót az adminisztrátornak: ' . $id;

        return $this->answer($request, 500, ErrorCode::InternalError, $message, ['error_id' => $id]);
    }

    private static function status(DomainException $e): int
    {
        return match (true) {
            $e instanceof AuthenticationException => 401,
            $e instanceof ForbiddenException => 403,
            $e instanceof NotFoundException => 404,
            $e instanceof ConflictException => 409,
            $e instanceof ValidationException => 422,
            $e instanceof BusyException => 503,
        };
    }
}
