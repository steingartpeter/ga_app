<?php

declare(strict_types=1);

use App\Core\Access;
use App\Core\Logger;
use App\Core\Response;
use App\Core\Route;
use App\Core\Router;
use App\Core\SessionManager;
use App\Http\HttpServices;
use App\Http\Kernel;
use Tests\Support\Assert;
use Tests\Support\Browser;
use Tests\Support\Suite;
use Tests\Support\WebApp;
use Tests\Support\World;

/** Webes alapréteg az útvonalak teljes listáján (spec-03, 3.6). */
return static function (Suite $suite): void {
    $public = ['GET /login', 'GET /m/login', 'POST /api/login'];
    $url = static fn (Route $route, int $id = 1): string => str_replace('{id}', (string) $id, $route->pattern);
    $name = static fn (Route $route): string => "{$route->method} {$route->pattern}";
    $isApi = static fn (Route $route): bool => str_starts_with($route->pattern, '/api/');

    $suite->integration('AC-106 user.manage jog nélkül a felhasználókezelés minden végpontja 403', static function (World $w) use ($url, $isApi): void {
        $web = $w->web();
        $target = $web->account('cel', ['auditor']);
        $owner = $w->owner('T1');
        foreach ($w->column("SELECT code FROM roles WHERE code <> 'admin'") as $role) {
            $web->account("u.{$role}", [$role], [$owner]);
            $b = $web->loggedIn("u.{$role}");
            $before = $w->snapshot();
            $checked = 0;
            foreach ($web->http->router->routes() as $route) {
                if (!str_contains($route->pattern, '/users')) {
                    continue;
                }
                $response = $b->send($route->method, $url($route, $target), ['version' => 1]);
                Assert::same(403, $response->status, "{$role}: {$route->method} {$route->pattern}");
                $isApi($route) && Browser::error($response, 403, 'FORBIDDEN');
                $checked++;
            }
            Assert::same(11, $checked, 'A felhasználókezelés útvonalainak száma');
            $w->assertUnchanged($before, "A(z) {$role} tiltott kérése változást hagyott");
        }
    });

    $suite->integration('AC-110 Minden állapotváltoztató végpont CSRF-token nélkül és hibás tokennel 403, változás nélkül', static function (World $w) use ($url): void {
        $web = $w->web();
        $web->account('anna', ['admin']);
        $id = $web->account('cel', ['auditor']);
        $b = $web->loggedIn('anna');
        $stranger = $web->loggedIn('cel');
        $before = $w->snapshot();
        $files = array_map(file_get_contents(...), $web->sessionFiles());
        $web->clock->advance('1 minute');
        $checked = 0;
        foreach ($web->http->router->routes() as $route) {
            if ($route->method === 'GET') {
                continue;
            }
            // Az üres token fejléc nélküli kérést jelent.
            foreach (['', 'x', str_repeat('0', 64), $stranger->csrf] as $token) {
                $forged = clone $b;
                $forged->csrf = $token;
                $body = ['username' => 'anna', 'password' => WebApp::PASSWORD, 'surface' => 'desktop', 'version' => 1];
                Browser::error($forged->send($route->method, $url($route, $id), $body), 403, 'CSRF_INVALID');
            }
            $checked++;
        }
        Assert::same(36, $checked, 'Állapotváltoztató végpontok száma');
        Browser::error($web->browser()->post('/api/login'), 403, 'CSRF_INVALID');
        $w->assertUnchanged($before, 'A CSRF-hibás kérés változást hagyott');
        Assert::same($files, array_map(file_get_contents(...), $web->sessionFiles()), 'A hibás kérés meghosszabbította a munkamenetet');
        Browser::data($b->get('/api/session'));
    });

    $suite->integration('AC-116 Várt felhasználó nélkül minden védett végpont 422, eltérőnél 409, változás és tevékenység nélkül', static function (World $w) use ($url, $name, $isApi): void {
        $web = $w->web();
        $web->account('anna', ['admin']);
        $id = $web->account('cel', ['auditor']);
        $b = $web->loggedIn('anna');
        $before = $w->snapshot();
        $files = array_map(file_get_contents(...), $web->sessionFiles());
        $web->clock->advance('1 minute');
        $optional = [];
        $checked = 0;
        foreach ($web->http->router->routes() as $route) {
            if (!$isApi($route) || $route->access->isPublic) {
                continue;
            }
            // A null fejléc nélküli kérés. A CSRF-token is hibás: a felhasználó ellenőrzése megelőzi.
            foreach ([null, '', '0', '-1', '1.0', '01', ' 1', "1\n", 'anna', '1, 1', str_repeat('9', 19)] as $value) {
                if ($route->access->withoutExpectedUser && ($value === null || $value === '')) {
                    $optional[$name($route)] = true;
                    continue;
                }
                $page = clone $b;
                $page->csrf = '';
                $page->expectedUser = $value;
                $error = Browser::error($page->send($route->method, $url($route, $id), ['version' => 1]), 422, 'INVALID_INPUT');
                Assert::same('X-Expected-User', $error['details']['field'], $name($route));
            }
            $page = clone $b;
            $page->csrf = '';
            $page->expectedUser = $id;
            Browser::error($page->send($route->method, $url($route, $id), ['version' => 1]), 409, 'USER_CHANGED');
            $checked++;
        }
        Assert::true($checked >= 13, 'Kimaradt végpontok.');
        Assert::same(['GET /api/session'], array_keys($optional), 'Várt felhasználó nélkül is hívható végpontok');
        $w->assertUnchanged($before, 'Az elutasított kérés változást hagyott');
        Assert::same($files, array_map(file_get_contents(...), $web->sessionFiles()), 'Az elutasított kérés meghosszabbította a munkamenetet');

        $b->expectedUser = null;
        Assert::same('anna', Browser::data($b->get('/api/session'))['user']['username']);
        Assert::same([200, 200], [$b->get('/users')->status, $b->get('/m')->status], 'Az oldalaknak nem kell a fejléc.');
    });

    $suite->integration('AC-114 Másik felhasználó sütijével a nyitott lap nem kap adatot, és a másik nevét sem tudja meg', static function (World $w): void {
        $web = $w->web();
        $annaId = $web->account('anna', ['admin']);
        $belaId = $web->account('bela', ['admin']);
        $page = $web->loggedIn('anna');
        $other = $web->loggedIn('bela');
        $page->cookie = $other->cookie;
        $files = array_map(file_get_contents(...), $web->sessionFiles());
        $web->clock->advance('5 minutes');
        foreach ([[], ['X-Background-Refresh' => '1']] as $headers) {
            foreach (['/api/users', "/api/users/{$annaId}", '/api/session'] as $path) {
                $response = $page->get($path, $headers);
                Assert::same(['code', 'message'], array_keys(Browser::error($response, 409, 'USER_CHANGED')));
                Assert::notContains('bela', $response->body);
                Assert::true(!isset($response->headers['Set-Cookie']), 'A válasz sütit ad.');
            }
        }
        // A kilépés sem a másik felhasználót lépteti ki, érvényes tokennel sem.
        $page->csrf = $other->csrf;
        Browser::error($page->post('/api/logout'), 409, 'USER_CHANGED');
        Assert::same($files, array_map(file_get_contents(...), $web->sessionFiles()), 'A másik felhasználó tevékenysége megváltozott');
        Browser::data($other->get('/api/users'));

        // A fejléc nem jogosultság: nyilvános belépésnél hatástalan, lejárt munkamenetnél pedig a 401 az első.
        $page->expectedUser = 'hibas';
        Assert::same($belaId, Browser::data($page->login('bela', WebApp::PASSWORD))['user_id']);
        $web->clock->advance('31 minutes');
        foreach ([null, 'hibas', $annaId] as $value) {
            $other->expectedUser = $value;
            Browser::error($other->get('/api/users'), 401, 'UNAUTHENTICATED');
        }
    });

    $suite->integration('AC-114 Ideiglenes jelszónál is a felhasználó ellenőrzése az első', static function (World $w): void {
        $web = $w->web();
        $annaId = $web->account('anna', ['admin']);
        $id = $web->account('bela', ['auditor']);
        $password = Browser::data($web->loggedIn('anna')->post("/api/users/{$id}/temporary-password", ['version' => 1]))['temporary_password'];
        $b = $web->browser();
        Browser::data($b->login('bela', $password));
        Browser::error($b->get('/api/session'), 403, 'PASSWORD_CHANGE_REQUIRED');
        $b->expectedUser = $annaId;
        foreach (['GET' => '/api/session', 'POST' => '/api/password'] as $method => $path) {
            Browser::error($b->send($method, $path, []), 409, 'USER_CHANGED');
        }
        $b->expectedUser = null;
        Browser::error($b->post('/api/password'), 422, 'INVALID_INPUT');
        Browser::error($b->get('/api/users'), 422, 'INVALID_INPUT');
    });

    $suite->integration('AC-111 Munkamenet nélkül a belépőoldalakon kívül minden útvonal elutasított', static function (World $w) use ($url, $name, $isApi, $public): void {
        $web = $w->web();
        [$exceptions, $withoutPermission] = [[], []];
        foreach ($web->http->router->routes() as $route) {
            if (!$route->access->isPublic && $route->access->permissions === []) {
                $withoutPermission[] = $name($route);
            }
            if ($route->access->isPublic) {
                $exceptions[] = $name($route);
                continue;
            }
            foreach (['', str_repeat('a', 64), '../../etc/passwd'] as $cookie) {
                $b = $web->browser();
                $b->cookie = $cookie;
                $response = $b->send($route->method, $url($route));
                if ($isApi($route)) {
                    Browser::error($response, 401, 'UNAUTHENTICATED');
                } else {
                    $login = str_starts_with($route->pattern, '/m') ? '/m/login' : '/login';
                    $return = in_array($route->pattern, ['/', '/m'], true) ? '' : '?return=' . rawurlencode($url($route));
                    Assert::same([303, $login . $return], [$response->status, $response->headers['Location']]);
                }
            }
        }
        sort($exceptions);
        Assert::same($public, $exceptions, 'Bejelentkezés nélkül elérhető útvonalak');
        sort($withoutPermission);
        Assert::same([
            'GET /', 'GET /api/session', 'GET /m', 'GET /m/password', 'GET /password', 'POST /api/logout', 'POST /api/password',
            'POST /api/requests/cancel',
        ], $withoutPermission, 'Külön jog nélkül elérhető útvonalak');
    });

    $suite->integration('Minden válaszon ott vannak a biztonsági fejlécek, és a süti védett', static function (World $w): void {
        $web = $w->web();
        $web->account('anna', ['admin']);
        $b = $web->browser();
        $responses = [
            $login = $b->get('/login'), $b->login('anna', 'rossz'), $entered = $b->login('anna', WebApp::PASSWORD), $b->get('/'),
            $b->get('/api/session'), $b->get('/nincs'), $b->get('/api/nincs'), $b->send('DELETE', '/api/users'), $web->browser()->get('/'),
        ];
        Assert::same([200, 401, 200, 200, 200, 404, 404, 405, 303], array_column($responses, 'status'));
        Assert::same('GET, POST', $responses[7]->headers['Allow']);
        foreach ($responses as $response) {
            $csp = $response->headers['Content-Security-Policy'];
            Assert::contains("default-src 'self'", $csp);
            Assert::contains("frame-ancestors 'none'", $csp);
            Assert::notContains('unsafe', $csp);
            Assert::same('max-age=31536000', $response->headers['Strict-Transport-Security']);
            Assert::same(['nosniff', 'DENY', 'no-store'], array_map(
                static fn (string $header): string => $response->headers[$header],
                ['X-Content-Type-Options', 'X-Frame-Options', 'Cache-Control'],
            ));
            Assert::true(preg_match('/<script|<style|\sstyle=|\son\w+=/i', WebApp::withoutModule($response->body)) === 0, 'Beágyazott script vagy style.');
        }
        foreach ([$login, $entered] as $response) {
            Assert::true(
                preg_match('/\A__Host-ga_session=[0-9a-f]{64}; Path=\/; Secure; HttpOnly; SameSite=Lax\z/', $response->headers['Set-Cookie']) === 1,
                'A süti jelzői hiányosak.',
            );
        }
    });

    $suite->integration('Hibás kérés: nem JSON törzs, túl nagy törzs, hibás JSON', static function (World $w): void {
        $b = $w->web()->browser();
        $b->get('/login');
        $token = ['X-CSRF-Token' => $b->csrf];
        Browser::error($b->send('POST', '/api/login', [], $token + ['Content-Type' => 'application/x-www-form-urlencoded']), 415, 'UNSUPPORTED_MEDIA_TYPE');
        Browser::error($b->post('/api/login', ['username' => str_repeat('x', 70_000)]), 413, 'PAYLOAD_TOO_LARGE');
        Browser::error($b->post('/api/login', ['username' => 'anna']), 422, 'INVALID_INPUT');
        Browser::error($b->post('/api/login', ['username' => ['a'], 'password' => 'x', 'surface' => 'desktop']), 422, 'INVALID_INPUT');
        Browser::error($b->post('/api/login', ['username' => 'a', 'password' => 'x', 'surface' => 'tv']), 422, 'INVALID_INPUT');
        Assert::same(0, $w->count('login_attempts'));
    });

    $suite->integration('AC-112 Váratlan kivétel: általános válasz hibaazonosítóval, részlet csak a naplóban', static function (World $w): void {
        $web = $w->web();
        $web->account('anna', ['admin']);
        $b = $web->loggedIn('anna');
        $secret = "SQLSTATE[42S02]: Table 'titkos_tabla' SELECT * FROM users";
        $w->environment->hook->after = static function (string $sql) use ($secret): void {
            str_contains($sql, 'COUNT(*)') && throw new PDOException($secret);
        };
        $responses = ['/api/users' => $b->get('/api/users'), '/users' => $b->get('/users')];
        $w->environment->hook->after = null;
        foreach ($responses as $path => $response) {
            Assert::same(500, $response->status);
            Assert::true(preg_match('/\b[0-9a-f]{12}\b/', $response->body, $match) === 1, 'Hiányzó hibaazonosító.');
            foreach (['SQLSTATE', 'titkos_tabla', 'SELECT', '.php', '/src/', '#0', 'PDOException'] as $detail) {
                Assert::notContains($detail, $response->body);
            }
            $entry = array_find(
                array_map(static fn (string $line): array => json_decode($line, true), explode("\n", trim($web->log()))),
                static fn (array $entry): bool => $entry['error_id'] === $match[0],
            );
            Assert::same([$secret, $path, 'PDOException'], [$entry['message'], $entry['path'], $entry['exception']]);
        }
        Browser::error($responses['/api/users'], 500, 'INTERNAL_ERROR');
    });

    $suite->integration('AC-112 A valódi adatbázishiba és a PHP-figyelmeztetés sem jut a válaszba', static function (World $w): void {
        $web = $w->web();
        $router = new Router();
        $router->add('GET', '/api/sql', Access::public(), static function () use ($w): Response {
            $w->environment->app->query('SELECT nincs_ilyen FROM users');

            return Response::data(null);
        });
        $router->add('GET', '/api/fajl', Access::public(), static fn (): Response => Response::data(file_get_contents('/nincs/ilyen')));
        $errors = HttpServices::errors(new Logger("{$web->root}/logs", 'web'));
        $kernel = new Kernel($router, new SessionManager("{$web->root}/sessions", $web->clock), $web->http->users->auth, $errors);
        foreach (['/api/sql', '/api/fajl'] as $path) {
            $response = new Browser($kernel, '192.0.2.1')->get($path);
            Browser::error($response, 500, 'INTERNAL_ERROR');
            Assert::notContains('nincs', $response->body);
        }
        Assert::contains('nincs_ilyen', $web->log());
    });

    $suite->integration('AC-113 A HTML-t tartalmazó név az oldalon és a JSON-ban is szöveg marad', static function (World $w): void {
        $web = $w->web();
        $web->account('anna', ['admin']);
        $b = $web->loggedIn('anna');
        $name = '<script>alert("x")</script><img src=x onerror=\'y\'>';
        $id = Browser::data($b->post('/api/users', [
            'username' => 'uj.nev', 'display_name' => $name, 'roles' => ['auditor'], 'owner_ids' => [],
        ]), 201)['user']['id'];
        foreach (['/users', "/users/{$id}"] as $path) {
            $html = WebApp::withoutModule($b->get($path)->body);
            Assert::contains('&lt;script&gt;alert(&quot;x&quot;)', $html);
            Assert::notContains('<script', $html);
            Assert::notContains('<img', $html);
        }
        $json = $b->get("/api/users/{$id}");
        Assert::same('application/json; charset=utf-8', $json->headers['Content-Type']);
        Assert::notContains('<', $json->body);
        Assert::same($name, Browser::data($json)['display_name']);
    });

    $suite->integration('Megbízható proxy mögött a továbbított cím számít, mástól a fejléc hatástalan', static function (World $w): void {
        $web = $w->web();
        $behindProxy = $web->services(['security' => ['trusted_proxies' => ['192.0.2.1']]])->kernel;
        $attempt = static function (Kernel $kernel, string $address, int $i): Response {
            $b = new Browser($kernel, $address);
            $b->get('/login');

            return $b->send('POST', '/api/login', ['username' => "nev{$i}", 'password' => 'rossz', 'surface' => 'desktop'], [
                'Content-Type' => 'application/json', 'X-CSRF-Token' => $b->csrf, 'X-Forwarded-For' => "203.0.113.{$i}, 198.51.100.{$i}",
            ]);
        };
        for ($i = 1; $i <= 31; $i++) {
            Browser::error($attempt($behindProxy, '192.0.2.1', $i), 401, 'LOGIN_FAILED');
        }
        for ($i = 1; $i <= 30; $i++) {
            Browser::error($attempt($web->http->kernel, '192.0.2.9', 100 + $i), 401, 'LOGIN_FAILED');
        }
        Browser::error($attempt($web->http->kernel, '192.0.2.9', 200), 429, 'LOGIN_LOCKED');
    });
};
