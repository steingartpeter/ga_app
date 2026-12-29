<?php

declare(strict_types=1);

namespace App\Http;

use App\Core\Assets;
use App\Core\Clock;
use App\Core\Logger;
use App\Core\Router;
use App\Core\SessionManager;
use App\Core\SystemClock;
use App\Core\TransactionManager;
use App\Core\View;
use App\Domain\Shared\RequestExecutor;
use App\Domain\Shared\RequestRepository;
use App\Domain\User\PasswordHasher;
use App\Domain\User\UserServices;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BlockingController;
use App\Http\Controllers\InboundFileController;
use App\Http\Controllers\ItemController;
use App\Http\Controllers\NewPartController;
use App\Http\Controllers\NoFitReportController;
use App\Http\Controllers\NoticeController;
use App\Http\Controllers\PackageController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\PutawayController;
use App\Http\Controllers\RequestController;
use App\Http\Controllers\ShipmentController;
use App\Http\Controllers\TransferController;
use App\Http\Controllers\UserController;
use PDO;
use SensitiveParameter;

/** A webalkalmazás bekötése egy adatbázis-kapcsolatra. */
final readonly class HttpServices
{
    private const string VIEWS = __DIR__ . '/../../views';
    private const string ASSETS = __DIR__ . '/../../public/assets';

    private function __construct(
        public Kernel $kernel,
        public Router $router,
        public UserServices $users,
        /** A raktári vezérlők szolgáltatásai; a Routes::register() előtt létrejön, így nekik átadható. */
        public WarehouseServices $warehouse,
    ) {
    }

    /** @param array<string, mixed> $config @param string $views az oldalak sablonjai; a hibaoldalé mindig az alkalmazásé */
    public static function create(
        PDO $pdo,
        #[SensitiveParameter] array $config,
        Clock $clock = new SystemClock(),
        ?PasswordHasher $hasher = null,
        string $views = self::VIEWS,
    ): self {
        $users = UserServices::create($pdo, $config, $clock, $hasher);
        $warehouse = new WarehouseServices($pdo, $config);
        $sessions = new SessionManager("{$config['storage_root']}/sessions", $clock);
        $view = new View($views, self::assets());
        $router = new Router();
        $returnPath = new ReturnPath($router);
        Routes::register(
            $router,
            new AuthController($users->auth, $sessions, $returnPath, $config['security']['trusted_proxies']),
            new UserController($users->users, $users->overview),
            new PageController($view, $users->overview, $returnPath, $warehouse),
            new RequestController(new RequestExecutor(new TransactionManager($pdo), new RequestRepository($pdo))),
            new ShipmentController($warehouse),
            new PackageController($warehouse),
            new NoticeController($warehouse),
            new PutawayController($warehouse),
            new NewPartController($warehouse),
            new NoFitReportController($warehouse),
            new TransferController($warehouse),
            new BlockingController($warehouse),
            new InboundFileController($warehouse),
            new ItemController($warehouse),
        );
        $errors = self::errors(new Logger("{$config['storage_root']}/logs", 'web'));

        return new self(new Kernel($router, $sessions, $users->auth, $errors), $router, $users, $warehouse);
    }

    /** Az alkalmazás elindulása előtti hibákhoz is használható. */
    public static function errors(?Logger $logger): ErrorResponder
    {
        return new ErrorResponder(self::view(), $logger);
    }

    /** Beállítás és adatbázis nélkül is használható. */
    public static function assets(): Assets
    {
        return new Assets(self::ASSETS);
    }

    private static function view(): View
    {
        return new View(self::VIEWS, self::assets());
    }
}
