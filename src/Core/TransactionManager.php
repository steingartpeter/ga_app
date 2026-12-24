<?php

declare(strict_types=1);

namespace App\Core;

use App\Domain\Shared\BusyException;
use LogicException;
use PDO;
use PDOException;
use Throwable;

/**
 * Tranzakció teljes újrapróbálással.
 *
 * READ COMMITTED szinten fut: a zárolás utáni olvasás így soha nem egy korábbi pillanatképet
 * lát, és az üres találatú zároló olvasás nem hagy részárat (gap lock). A kölcsönös kizárást
 * a zárolt tárhely- és cikksorok adják.
 */
final class TransactionManager
{
    private const int MAX_ATTEMPTS = 3;
    private const int LOCK_WAIT_TIMEOUT = 1205;
    private const int DEADLOCK = 1213;

    private bool $configured = false;

    public function __construct(
        private readonly PDO $pdo,
        private readonly int $lockWaitSeconds = 5,
    ) {
    }

    /**
     * A $work többször is lefuthat, ezért adatbázison kívüli mellékhatása nem lehet.
     * Egymásba ágyazni nem lehet: a belső hiba elkapása félkész könyvelést véglegesíthetne.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function run(callable $work): mixed
    {
        if ($this->pdo->inTransaction()) {
            throw new LogicException('Már fut tranzakció ezen a kapcsolaton.');
        }

        for ($attempt = 1; ; $attempt++) {
            try {
                $this->begin();
                $result = $work();
                $this->pdo->commit();

                return $result;
            } catch (Throwable $e) {
                $this->rollBack();
                if (!self::isRetryable($e)) {
                    throw $e;
                }
                if ($attempt >= self::MAX_ATTEMPTS) {
                    throw new BusyException($e);
                }
                usleep(random_int(5_000, 25_000) * $attempt);
            }
        }
    }

    private function begin(): void
    {
        if (!$this->configured) {
            $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = ' . $this->lockWaitSeconds);
            $this->configured = true;
        }
        $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $this->pdo->beginTransaction();
    }

    /** Mindig explicit ROLLBACK: az 1205 csak az utasítást görgeti vissza, a tranzakció nyitva marad. */
    private function rollBack(): void
    {
        try {
            $this->pdo->exec('ROLLBACK');
        } catch (PDOException) {
            // Megszakadt kapcsolatnál a szerver már visszagörgetett; ne takarja el az eredeti hibát.
        }
    }

    private static function isRetryable(Throwable $e): bool
    {
        return $e instanceof RetryTransaction
            || ($e instanceof PDOException
                && in_array($e->errorInfo[1] ?? null, [self::LOCK_WAIT_TIMEOUT, self::DEADLOCK], true));
    }
}
