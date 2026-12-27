<?php

declare(strict_types=1);

namespace App\Http;

use App\Domain\Inbound\InboundServices;
use App\Domain\Stock\Gateway\AbsentModules;
use App\Domain\Stock\StockServices;
use App\Interface\Outbox\OutboxServices;
use PDO;
use SensitiveParameter;

/**
 * A raktári modulok a vezérlőknek. Mindegyik az első használatkor jön létre, ezért a belépés és a felhasználókezelés nem
 * építi fel őket. A vezérlő ezt az osztályt kapja meg, és a szolgáltatást a kérés kiszolgálásakor kéri el.
 */
final class WarehouseServices
{
    private ?StockServices $stock = null;
    private ?InboundServices $inbound = null;
    private ?OutboxServices $outbox = null;

    /** @param array<string, mixed> $config a config/config.php teljes tartalma */
    public function __construct(
        private readonly PDO $pdo,
        #[SensitiveParameter] private readonly array $config,
    ) {
    }

    public function stock(): StockServices
    {
        // A szedési, a rendelési és a leltármodul elkészültekor itt kell a helyettesítőt lecserélni.
        $absent = new AbsentModules();

        return $this->stock ??= StockServices::create(
            $this->pdo,
            $absent,
            $absent,
            InboundServices::stockGateway($this->pdo),
            $absent,
        );
    }

    public function inbound(): InboundServices
    {
        return $this->inbound ??= InboundServices::create($this->pdo, $this->withoutSecrets());
    }

    public function outbox(): OutboxServices
    {
        return $this->outbox ??= OutboxServices::create($this->pdo, $this->withoutSecrets());
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['config' => '***'];
    }

    /** Fájlt csak a cron-folyamatok töltenek le és küldenek, ezért a partnerek titkai a webes modulokba nem jutnak el. */
    private function withoutSecrets(): array
    {
        return ['interface' => ['secrets' => []] + $this->config['interface']] + $this->config;
    }
}
