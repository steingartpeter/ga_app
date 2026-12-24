<?php

declare(strict_types=1);

use Tests\Support\Assert;
use Tests\Support\Environment;
use Tests\Support\Suite;

return static function (Suite $suite): void {
    /** @return array{int, string} kilépési kód és teljes kimenet */
    $run = static function (string $script, string $localConfig, string ...$arguments): array {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . "/../../{$script}", ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            env_vars: ['GA_APP_LOCAL_CONFIG' => $localConfig] + getenv(),
        );
        $output = stream_get_contents($pipes[1]);

        return [proc_close($process), $output];
    };

    $suite->unit('A futtató csak _test végű adatbázist fogad el', static function (): void {
        Environment::assertTestDatabase('ga_app_test');
        foreach (['ga_app', 'test', 'ga_app_test2', ''] as $name) {
            Assert::throws(RuntimeException::class, static fn (): null => Environment::assertTestDatabase($name));
        }
    });

    $suite->unit('A futtató nem indul nem tesztadatbázissal', static function () use ($run): void {
        $file = tempnam(sys_get_temp_dir(), 'cfg');
        try {
            // Nem létező adatbázisnév: a leállásnak a kapcsolódás előtt kell megtörténnie.
            file_put_contents($file, "<?php return ['database' => ['app' => ['name' => 'nincs_ilyen', 'user' => 'x']]];");
            [$code, $output] = $run('tests/run.php', $file);
        } finally {
            unlink($file);
        }
        Assert::same(2, $code, $output);
        Assert::contains('nem tesztadatbázis', $output);
    });

    $suite->unit('A futtató nem indul beállításfájl megadása nélkül', static function () use ($run): void {
        [$code, $output] = $run('tests/run.php', '');
        Assert::same(2, $code, $output);
        Assert::contains('GA_APP_LOCAL_CONFIG', $output);
    });

    $suite->unit('Hiányzó beállításfájlnál a migráció leáll, és nem vált másik adatbázisra', static function () use ($run): void {
        [$code, $output] = $run('bin/migrate.php', '/nincs/ilyen.php', 'status');
        Assert::same(1, $code, $output);
        Assert::contains('beállításfájl nem található', $output);
    });

    $suite->unit('Hibás migrációs parancs használati útmutatót és hibakódot ad', static function () use ($run): void {
        [$code, $output] = $run('bin/migrate.php', '/nincs/ilyen.php', 'resolve', '14', 'applied');
        Assert::same(1, $code, $output);
        Assert::contains('Használat:', $output);
    });
};
