<?php

declare(strict_types=1);

use Tests\Support\Assert;
use Tests\Support\Suite;
use Tests\Support\WebApp;
use Tests\Support\World;

/** Végponttól végpontig: valódi HTTP-kérések és sütik a public/index.php-n át, a beépített PHP-kiszolgálóval. */
return static function (Suite $suite): void {
    /** @param callable(callable): void $body a kérésküldőt kapja */
    $withServer = static function (string $configFile, callable $body): void {
        // A rendszer ad szabad portot; csak a helyi gépről érhető el.
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($probe, false);
        fclose($probe);
        $server = proc_open(
            [PHP_BINARY, '-S', $address, '-t', __DIR__ . '/../../public'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            env_vars: ['GA_APP_LOCAL_CONFIG' => $configFile] + getenv(),
        );
        $cookies = [];
        $userId = '';
        $request = static function (string $method, string $path, ?array $data = null, string $csrf = '') use ($address, &$cookies, &$userId): array {
            $headers = [];
            $curl = curl_init("http://{$address}{$path}");
            curl_setopt_array($curl, [
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_PROXY => '',
                // A curl a „/../” részt különben kiszedné, és a kilépési kísérlet el sem jutna a kiszolgálóhoz.
                CURLOPT_PATH_AS_IS => true,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', "X-CSRF-Token: {$csrf}", "X-Expected-User: {$userId}"],
                // A Secure sütit a curl HTTP-n nem küldené vissza, ezért a teszt maga kezeli.
                CURLOPT_COOKIE => implode('; ', array_map(static fn (string $k): string => "{$k}={$cookies[$k]}", array_keys($cookies))),
                CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$headers, &$cookies): int {
                    if (str_contains($line, ':')) {
                        [$name, $value] = explode(':', trim($line), 2);
                        $headers[strtolower($name)] = trim($value);
                        if (strtolower($name) === 'set-cookie') {
                            [$cookie, $content] = explode('=', explode(';', trim($value))[0], 2);
                            $cookies[$cookie] = $content;
                        }
                    }

                    return strlen($line);
                },
            ]);
            if ($data !== null) {
                curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($data));
            }
            $text = curl_exec($curl);
            Assert::true($text !== false, 'A kiszolgáló nem válaszolt: ' . curl_error($curl));

            // Belépés után minden kérés a lap felhasználójával megy.
            $userId = json_decode($text, true)['data']['user_id'] ?? $userId;

            return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $text, $headers];
        };
        try {
            $deadline = hrtime(true) + 10_000_000_000;
            while (!is_resource($socket = @stream_socket_client("tcp://{$address}", timeout: 1))) {
                Assert::true(hrtime(true) < $deadline && proc_get_status($server)['running'], 'A kiszolgáló nem indult el.');
                usleep(20_000);
            }
            fclose($socket);
            $body($request);
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    };

    $suite->integration('Belépés, felhasználókezelés és kilépés valódi kiszolgálón át', static function (World $w) use ($withServer): void {
        $web = $w->web();
        $web->account('anna', ['admin']);
        $withServer(WebApp::configFile($web->root), static function (callable $request) use ($web): void {
            [$status, , $headers] = $request('GET', '/users?page=1');
            Assert::same([303, '/login?return=%2Fusers'], [$status, $headers['location']]);

            [$status, $html, $headers] = $request('GET', '/login');
            Assert::same(200, $status);
            Assert::contains('Secure; HttpOnly; SameSite=Lax', $headers['set-cookie']);
            Assert::contains("default-src 'self'", $headers['content-security-policy']);
            Assert::true(!isset($headers['x-powered-by']), 'A PHP verziója látszik.');
            preg_match('/name="csrf-token" content="(\w+)"/', $html, $match);
            $credentials = ['username' => 'Anna', 'password' => WebApp::PASSWORD, 'surface' => 'desktop', 'return_to' => '/users'];
            Assert::same(403, $request('POST', '/api/login', $credentials)[0]);
            [$status, $json] = $request('POST', '/api/login', $credentials, $match[1]);
            Assert::same(200, $status, $json);
            $data = json_decode($json, true)['data'];
            Assert::same('/users', $data['redirect']);
            Assert::same(0600, fileperms($web->sessionFiles()[0]) & 0777);

            Assert::contains('anna neve', $request('GET', '/users')[1]);
            [$status, $json] = $request('POST', '/api/users', [
                'username' => 'uj.kollega', 'display_name' => 'Új Kolléga', 'roles' => ['auditor'], 'owner_ids' => [],
            ], $data['csrf_token']);
            Assert::same(201, $status, $json);
            $id = json_decode($json, true)['data']['user']['id'];
            Assert::same(200, $request('PUT', "/api/users/{$id}", [
                'version' => 1, 'display_name' => 'Módosított', 'roles' => ['auditor'], 'owner_ids' => [],
            ], $data['csrf_token'])[0]);
            Assert::same(['uj.kollega'], array_column(json_decode($request('GET', '/api/users?q=m%C3%B3dos')[1], true)['data']['users'], 'username'));
            [$status, $text] = $request('HEAD', '/api/session');
            Assert::same([200, ''], [$status, $text]);

            Assert::same(200, $request('POST', '/api/logout', [], $data['csrf_token'])[0]);
            Assert::same(401, $request('GET', '/api/session')[0]);
            // A lap stílusai, képe és modulja munkamenet nélkül letölthető; a modul lenyomatos címe tárolható.
            preg_match_all('~(?:href|src)="((?:/index\.php)?/assets/[^"]+)"~', $html, $assets);
            Assert::same(4, count($assets[1]));
            foreach ($assets[1] as $asset) {
                [$status, $text, $headers] = $request('GET', $asset);
                $file = preg_replace('~\A/index\.php/assets/\w+|\?.*|\A/assets~', '', $asset);
                Assert::same([200, file_get_contents(__DIR__ . "/../../public/assets{$file}")], [$status, $text], $asset);
                Assert::true(!isset($headers['set-cookie']), $asset);
            }
            Assert::same(
                ['text/javascript; charset=utf-8', 'public, max-age=31536000, immutable', 'nosniff'],
                [$headers['content-type'], $headers['cache-control'], $headers['x-content-type-options']],
            );
            // A public mappán kívüli fájl nem érhető el.
            foreach (['/config/config.php', '/../config/config.php', '/storage/logs/web.log', dirname($asset, 2) . '/../../../config/config.php',
                dirname($asset, 2) . '/%2e%2e/%2e%2e/%2e%2e/config/config.php'] as $path) {
                [$status, $text] = $request('GET', $path);
                Assert::same(404, $status, $path);
                Assert::notContains('database', $text);
            }
        });
    });

    $suite->integration('AC-112 Elérhetetlen adatbázisnál is általános hibaválasz készül', static function (World $w) use ($withServer): void {
        $web = $w->web();
        file_put_contents("{$web->root}/config.php", '<?php return ' . var_export([
            'storage_root' => $web->root,
            'database' => ['app' => ['host' => '127.0.0.1', 'port' => 1, 'name' => 'nincs_test', 'user' => 'titkos_nev', 'password' => 'titkos_jelszo']],
        ], true) . ';');
        $withServer("{$web->root}/config.php", static function (callable $request): void {
            foreach (['/api/session', '/login'] as $path) {
                [$status, $text, $headers] = $request('GET', $path);
                Assert::same(500, $status);
                Assert::contains('Váratlan hiba', $text);
                Assert::contains("default-src 'self'", $headers['content-security-policy']);
                Assert::true(preg_match('/titkos|SQLSTATE|nincs_test|\.php/', $text) === 0, "Részlet a válaszban: {$text}");
            }
        });
        Assert::notContains('titkos_jelszo', $web->log());
    });
};
