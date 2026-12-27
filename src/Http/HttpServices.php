<?php

declare(strict_types=1);

namespace App\Http;

use App\Core\Clock;
use App\Core\Logger;
use App\Core\Router;
use App\Core\SessionManager;
use App\Core\SystemClock;
use App\Core\View;
use App\Domain\User\PasswordHasher;
use App\Domain\User\UserServices;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\UserController;
use PDO;
use SensitiveParameter;

/** A webalkalmazás bekötése egy adatbázis-kapcsolatra. */
final readonly class HttpServices
{
    private const string VIEWS = __DIR__ . '/../../views';

    private function __construct(public Kernel $kernel, public Router $router, public UserServices $users)
    {
    }

    /** @param array<string, mixed> $config */
    public static function create(
        PDO $pdo,
        #[SensitiveParameter] array $config,
        Clock $clock = new SystemClock(),
        ?PasswordHasher $hasher = null,
    ): self {
        $users = UserServices::create($pdo, $config, $clock, $hasher);
        $sessions = new SessionManager("{$config['storage_root']}/sessions", $clock);
        $view = new View(self::VIEWS);
        $router = new Router();
        $returnPath = new ReturnPath($router);
        Routes::register(
            $router,
            new AuthController($users->auth, $sessions, $returnPath, $config['security']['trusted_proxies']),
            new UserController($users->users, $users->overview),
            new PageController($view, $users->overview, $returnPath),
        );
        $errors = self::errors(new Logger("{$config['storage_root']}/logs", 'web'));

        return new self(new Kernel($router, $sessions, $users->auth, $errors), $router, $users);
    }

    /** Az alkalmazás elindulása előtti hibákhoz is használható. */
    public static function errors(?Logger $logger): ErrorResponder
    {
        return new ErrorResponder(new View(self::VIEWS), $logger);
    }
}
