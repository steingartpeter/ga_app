<?php

declare(strict_types=1);

namespace Tests\Support;

use Throwable;

final class Suite
{
    /** @var list<array{file: string, name: string, integration: bool, body: callable}> */
    private array $tests = [];
    private string $file = '';

    public function __construct(private readonly Environment $environment)
    {
    }

    public function load(string $file): void
    {
        $this->file = basename(dirname($file)) . '/' . basename($file, '.php');
        (require $file)($this);
    }

    /** @param callable(): void $body */
    public function unit(string $name, callable $body): void
    {
        $this->tests[] = ['file' => $this->file, 'name' => $name, 'integration' => false, 'body' => $body];
    }

    /** Tiszta adatból indul, és a végén minden készletinvariáns automatikusan lefut. @param callable(World): void $body */
    public function integration(string $name, callable $body): void
    {
        $this->tests[] = ['file' => $this->file, 'name' => $name, 'integration' => true, 'body' => $body];
    }

    public function run(string $filter): int
    {
        $selected = array_filter(
            $this->tests,
            static fn (array $t): bool => $filter === '' || mb_stripos("{$t['file']} {$t['name']}", $filter) !== false,
        );
        if ($selected === []) {
            fwrite(STDERR, "Nincs a szűrőnek megfelelő teszt: {$filter}" . PHP_EOL);

            return 2;
        }

        $started = hrtime(true);
        $passed = 0;
        $failed = [];
        $skipped = [];
        $file = '';
        try {
            foreach ($selected as $test) {
                if ($test['file'] !== $file) {
                    $file = $test['file'];
                    echo PHP_EOL, $file, PHP_EOL;
                }
                $begin = hrtime(true);
                try {
                    $this->runOne($test);
                    $passed++;
                    $mark = 'ok     ';
                } catch (SkipTest $e) {
                    $skipped[] = "{$test['name']}\n     {$e->getMessage()}";
                    $mark = 'KIHAGY ';
                } catch (Throwable $e) {
                    $failed[] = "{$test['file']}: {$test['name']}\n" . self::describe($e);
                    $mark = 'BUKOTT ';
                }
                printf("  %s%s (%d ms)\n", $mark, $test['name'], (hrtime(true) - $begin) / 1_000_000);
            }
        } finally {
            $this->environment->clean();
        }

        foreach (['Kihagyott' => $skipped, 'Bukott' => $failed] as $title => $entries) {
            foreach ($entries as $index => $entry) {
                echo $index === 0 ? PHP_EOL . $title . ' tesztek' . PHP_EOL : '', '  ', $index + 1, ') ', $entry, PHP_EOL;
            }
        }
        printf(
            "\nSikeres: %d, bukott: %d, kihagyott: %d. Futási idő: %.1f s\n",
            $passed,
            count($failed),
            count($skipped),
            (hrtime(true) - $started) / 1_000_000_000,
        );

        return $failed === [] ? 0 : 1;
    }

    /** @param array{integration: bool, body: callable} $test */
    private function runOne(array $test): void
    {
        if (!$test['integration']) {
            ($test['body'])();

            return;
        }
        $this->environment->clean();
        $world = new World($this->environment);
        try {
            ($test['body'])($world);
        } finally {
            $this->environment->hook->after = null;
            $world->stopWorkers();
        }
        $world->assertInvariants();
    }

    private static function describe(Throwable $e): string
    {
        $text = '     ' . ($e instanceof AssertionFailed ? '' : $e::class . ': ')
            . str_replace("\n", "\n     ", $e->getMessage());
        $root = dirname(__DIR__, 2) . '/';
        $frames = [['file' => $e->getFile(), 'line' => $e->getLine()], ...$e->getTrace()];
        foreach ($frames as $frame) {
            $path = str_replace($root, '', $frame['file'] ?? '');
            // A segédosztályok sorai nem visznek közelebb a hibához.
            if ($path !== '' && !str_starts_with($path, 'tests/Support/') && $path !== 'tests/run.php') {
                $text .= "\n       {$path}:" . ($frame['line'] ?? 0);
            }
        }

        return $text;
    }
}
