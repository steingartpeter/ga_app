<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\TransactionManager;
use App\Domain\Shared\RequestExecutor;
use App\Domain\Shared\RequestId;
use App\Domain\Shared\RequestRepository;
use App\Domain\User\Actor;
use PDO;

/** Függő kérés visszavonása külön folyamatban vagy kapcsolaton. */
final readonly class CancelCall implements DatabaseCall
{
    public function __construct(private Actor $actor, private RequestId $requestId, private int $lockWaitSeconds = 5)
    {
    }

    public function run(PDO $pdo): bool
    {
        return new RequestExecutor(new TransactionManager($pdo, $this->lockWaitSeconds), new RequestRepository($pdo))
            ->cancel($this->actor, $this->requestId);
    }
}
