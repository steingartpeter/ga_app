<?php

declare(strict_types=1);

namespace Tests\Support;

use PDO;

/** Külön PHP-folyamat saját adatbázis-kapcsolattal; a szülővel soronkénti üzenetekkel egyeztet. */
final class Worker
{
    private const int TIMEOUT_SECONDS = 30;

    private ?Outcome $outcome = null;

    /**
     * @param resource $process
     * @param array<int, resource> $pipes
     */
    private function __construct(private $process, private readonly array $pipes, private readonly int $connectionId)
    {
    }

    /** @param array<string, mixed> $job */
    public static function start(array $job): self
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/worker_process.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w']],
            $pipes,
        );
        Assert::true(is_resource($process), 'A külön folyamat nem indítható.');
        fwrite($pipes[0], self::encode($job) . "\n");

        return new self($process, $pipes, self::readFrom($pipes[1], 'ready'));
    }

    public static function encode(mixed $value): string
    {
        return base64_encode(serialize($value));
    }

    public static function decode(string $line): mixed
    {
        return unserialize(base64_decode(trim($line), true));
    }

    /** Indulás, illetve továbblépés a megállási pontról. */
    public function go(): void
    {
        fwrite($this->pipes[0], "go\n");
    }

    public function waitUntilPaused(): void
    {
        self::readFrom($this->pipes[1], 'paused');
    }

    /**
     * Feltételre vár, nem időre: a folyamat saját kapcsolata sorzárra vár. Más adatbázis vagy
     * egyszerre futó teszt zárai nem számítanak.
     */
    public function waitUntilBlocked(PDO $control): void
    {
        $waiting = $control->prepare(
            'SELECT COUNT(*) FROM performance_schema.data_lock_waits w
             JOIN performance_schema.threads t ON t.THREAD_ID = w.REQUESTING_THREAD_ID
             WHERE t.PROCESSLIST_ID = ?',
        );
        $deadline = hrtime(true) + self::TIMEOUT_SECONDS * 1_000_000_000;
        while (hrtime(true) < $deadline) {
            $waiting->execute([$this->connectionId]);
            if ((int) $waiting->fetchColumn() > 0) {
                return;
            }
            $read = [$this->pipes[1]];
            $none = null;
            if (stream_select($read, $none, $none, 0, 2_000) === 1) {
                throw new AssertionFailed('A második művelet nem várt zárra, hanem lefutott: '
                    . json_encode($this->outcome()->error, JSON_UNESCAPED_UNICODE));
            }
        }
        throw new AssertionFailed('A második művelet nem jutott el zárra várakozásig.');
    }

    public function outcome(): Outcome
    {
        return $this->outcome ??= self::readFrom($this->pipes[1], 'done');
    }

    public function processId(): int
    {
        return proc_get_status($this->process)['pid'];
    }

    public function stop(): void
    {
        if (!is_resource($this->process)) {
            return;
        }
        if (proc_get_status($this->process)['running']) {
            proc_terminate($this->process, 9);
        }
        array_map(fclose(...), array_filter($this->pipes, is_resource(...)));
        proc_close($this->process);
    }

    /** @param resource $pipe */
    private static function readFrom($pipe, string $event): mixed
    {
        $read = [$pipe];
        $none = null;
        Assert::true(
            stream_select($read, $none, $none, self::TIMEOUT_SECONDS) === 1,
            "A külön folyamat nem válaszolt időben (várt üzenet: {$event}).",
        );
        $line = fgets($pipe);
        Assert::true($line !== false, "A külön folyamat megszakadt (várt üzenet: {$event}).");
        [$received, $value] = self::decode($line);
        if ($received !== $event) {
            throw new AssertionFailed("Várt üzenet: {$event}, érkezett: {$received} "
                . ($value instanceof Outcome ? json_encode($value->error, JSON_UNESCAPED_UNICODE) : ''));
        }

        return $value;
    }
}
