<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Inbound\InboundServices;
use App\Domain\Inbound\NoticeService;
use App\Domain\Inbound\ReceivingService;
use App\Domain\Item\ItemService;
use App\Domain\Stock\StockMovementService;
use App\Domain\Stock\StockServices;
use LogicException;
use PDO;

/** A tesztelt szolgáltatások egy kapcsolaton; a művelet neve egyértelműen megadja, melyik szolgáltatásé. */
final readonly class Services
{
    /** Az első nem kap kérésazonosítót, a többi igen. */
    public const array CLASSES = [
        ItemService::class, StockMovementService::class, ReceivingService::class, NoticeService::class,
    ];

    public FakeModules $modules;
    public InboundServices $inbound;
    /** @var array<class-string, object> */
    private array $services;

    public function __construct(PDO $pdo)
    {
        $this->modules = new FakeModules(InboundServices::stockGateway($pdo));
        $this->inbound = InboundServices::create($pdo, Environment::config());
        $stock = StockServices::create($pdo, $this->modules, $this->modules, $this->modules, $this->modules);
        $this->services = [
            ItemService::class => $stock->items,
            StockMovementService::class => $stock->movements,
            ReceivingService::class => $this->inbound->receiving,
            NoticeService::class => $this->inbound->notices,
        ];
    }

    public function owning(string $method): object
    {
        return $this->services[self::classOf($method)];
    }

    public static function takesRequestId(string $method): bool
    {
        return self::classOf($method) !== ItemService::class;
    }

    /** @return class-string */
    private static function classOf(string $method): string
    {
        return array_find(self::CLASSES, static fn (string $class): bool => method_exists($class, $method))
            ?? throw new LogicException("Ismeretlen művelet: {$method}.");
    }
}
