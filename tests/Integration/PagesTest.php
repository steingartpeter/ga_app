<?php

declare(strict_types=1);

use App\Core\Request;
use App\Core\Response;
use App\Http\HttpServices;
use Tests\Support\Assert;
use Tests\Support\Browser;
use Tests\Support\Suite;
use Tests\Support\WebApp;
use Tests\Support\World;

/** A képernyők kiszolgálón készülő része (spec-03, 3.7). */
return static function (Suite $suite): void {
    /** Az oldal HTML-je, miután a CSP-nek megfelel, és minden hivatkozott fájlja létezik. */
    $checked = static function (Response $response, int $status = 200): string {
        Assert::same($status, $response->status);
        $html = $response->body;
        Assert::true(
            // Az attribútum csak címkén belül számít: szövegként, átalakítva a felhasználó nevében is állhat.
            preg_match('/<script|<style|<[^>]*\s(?:style|on\w+)\s*=|javascript:/i', WebApp::withoutModule($html), $match) === 0,
            'Beágyazott script vagy style: ' . ($match[0] ?? ''),
        );
        preg_match_all('~(?:href|src)="(/index\.php/[^"]+)"~', $html, $modules);
        // A hibaoldalnak nincs modulja.
        Assert::same($status === 200 ? 1 : 0, count($modules[1]), 'A hivatkozott modulok száma');
        foreach ($modules[1] as $path) {
            Assert::same(200, HttpServices::assets()->respond(new Request('GET', $path))?->status, "Hiányzó modul: {$path}");
        }
        preg_match_all('~(?:href|src)="(/assets/[^"?]+)\?v=[0-9a-f]{16}"~', $html, $files);
        Assert::same(3, count($files[1]), 'A hivatkozott stílusok és képek száma');
        foreach ($files[1] as $path) {
            Assert::true(is_file(__DIR__ . "/../../public{$path}"), "Hiányzó fájl: {$path}");
        }
        preg_match_all('/\sid="([^"]+)"/', $html, $ids);
        Assert::same(array_unique($ids[1]), $ids[1], 'Ismétlődő id');
        preg_match_all('/<label for="([^"]+)"/', $html, $labels);
        Assert::same([], array_diff($labels[1], $ids[1]), 'Mező nélküli címke');

        return $html;
    };
    /** @return list<string> */
    $links = static function (string $html): array {
        preg_match_all('~href="(/[^"]*)"~', $html, $found);

        return array_values(array_unique(array_filter($found[1], static fn (string $url): bool => !str_starts_with($url, '/assets/'))));
    };

    $suite->integration('Minden szerepkör minden oldala megjelenik, a menü a jogokhoz igazodik', static function (World $w) use ($checked, $links): void {
        $web = $w->web();
        $owner = $w->owner('T1');
        foreach (['/login', '/m/login', '/login?return=/users'] as $path) {
            $checked($web->browser()->get($path));
        }
        foreach ($w->column('SELECT code FROM roles') as $role) {
            $id = $web->account("u.{$role}", [$role], [$owner]);
            $b = $web->loggedIn("u.{$role}");
            $isAdmin = $role === 'admin';
            $home = $checked($b->get('/'));
            Assert::same($isAdmin, in_array('/users', $links($home), true), "{$role}: menüpont");
            Assert::same(!$isAdmin, str_contains($home, 'nincs olyan menüpont'), "{$role}: üres menü üzenete");
            foreach (['/m', '/password', '/m/password'] as $path) {
                Assert::same($isAdmin && $path === '/password', in_array('/users', $links($checked($b->get($path))), true), "{$role}: {$path}");
            }
            foreach (['/users', "/users/{$id}"] as $path) {
                $checked($b->get($path), $isAdmin ? 200 : 403);
            }
            // Nem létező vagy tiltott oldalra egyik kezdőlap sem mutat.
            foreach (['/', '/m'] as $path) {
                foreach ($links($b->get($path)->body) as $link) {
                    Assert::same(200, $b->get($link)->status, "{$role}: {$link}");
                }
                Assert::contains('data-logout', $b->get($path)->body);
            }
        }
    });

    $suite->integration('AC-117 Az átvétel oldalai receipt.confirm joggal nyílnak meg; csak keretek, adat nélkül', static function (World $w) use ($checked, $links): void {
        $web = $w->web();
        $owner = $w->owner('T1');
        $package = $w->package($owner, [[$w->item($owner, 'P-1'), 5]]);
        $paths = [
            '/m/receiving', '/m/unpack', "/m/shipments/{$w->shipmentOf($package)}", "/m/shipments/{$w->shipmentOf($package)}/finish", "/m/packages/{$package}",
            // A nem létezőnél a 404-et az adatkérés adja.
            '/m/shipments/999999999', '/m/shipments/999999999/finish', '/m/packages/999999999',
        ];
        foreach ($w->column('SELECT code FROM roles') as $role) {
            $web->account("u.{$role}", [$role], [$owner]);
            $b = $web->loggedIn("u.{$role}", 'mobile');
            $allowed = in_array($role, ['warehouse_worker', 'trouble_shooter', 'warehouse_manager', 'admin'], true);
            Assert::same($allowed, in_array('/m/receiving', $links($checked($b->get('/m'))), true), "{$role}: menüpont");
            foreach ($paths as $path) {
                $html = $checked($b->get($path), $allowed ? 200 : 403);
                foreach (['SZ-1', 'K-1', 'P-1', 'T1 Kitalált'] as $data) {
                    Assert::notContains($data, $html, $path);
                }
                if ($allowed && preg_match('~/(\d+)~', $path, $id) === 1) {
                    Assert::contains($id[1], $html, "{$path}: azonosító");
                }
            }
        }
    });

    $suite->integration('A menüpontok joga megegyezik az útvonaluk jogával', static function (World $w): void {
        $routes = array_column(
            array_filter($w->web()->http->router->routes(), static fn ($route): bool => $route->method === 'GET'),
            'access',
            'pattern',
        );
        foreach (array_merge(...array_values(require __DIR__ . '/../../views/menu.php')) as $item) {
            Assert::true($item['permissions'] !== [], "{$item['path']}: jog nélküli menüpont senkinek nem látszik.");
            Assert::same($item['permissions'], $routes[$item['path']]->permissions, $item['path']);
        }
    });

    $suite->integration('AC-113 HTML-t tartalmazó név, tulajdonos és keresés minden oldalon szöveg marad', static function (World $w) use ($checked): void {
        $web = $w->web();
        $evil = '"><script>alert(1)</script><img src=x onerror=\'y\'>';
        $id = $web->account('anna', ['admin']);
        $owner = $w->owner('T1');
        $w->sql('UPDATE users SET display_name = ? WHERE id = ?', [$evil, $id]);
        $w->sql('UPDATE owners SET name = ? WHERE id = ?', [$evil, $owner]);
        $b = $web->loggedIn('anna');
        foreach (['/', '/m', '/password', '/users', "/users/{$id}", '/users?q=' . rawurlencode($evil)] as $path) {
            $html = WebApp::withoutModule($b->get($path)->body);
            Assert::notContains('<script', $html);
            Assert::notContains('<img', $html);
            Assert::contains('&lt;script&gt;alert(1)', $html, $path);
        }
        $checked($b->get('/m/password'));
    });

    $suite->integration('Lista: szűrő a mezőkben, lapozás a szűrő megtartásával, üres eredmény', static function (World $w) use ($checked, $links): void {
        $web = $w->web();
        foreach (['anna' => 'admin', 'bela' => 'auditor', 'cili' => 'auditor'] as $username => $role) {
            $web->account($username, [$role]);
        }
        $web->account('dora', ['auditor'], status: 'INACTIVE');
        $b = $web->loggedIn('anna');
        $html = $checked($b->get('/users?status=ACTIVE&q=neve&size=1&page=2'));
        Assert::contains('value="neve"', $html);
        Assert::contains('<option value="ACTIVE" selected>', $html);
        Assert::contains('>bela neve</a>', $html);
        Assert::contains('Ellenőr', $html);
        foreach ([1, 3] as $page) {
            Assert::contains("/users?q=neve&amp;status=ACTIVE&amp;size=1&amp;page={$page}", $html);
        }
        Assert::contains('badge-off">Inaktív', $b->get('/users')->body);
        Assert::contains('Nincs a szűrésnek megfelelő', $checked($b->get('/users?q=nincsilyen')));
        Assert::contains('Ezen a lapon már nincs', $checked($b->get('/users?page=9')));
        Assert::contains('Ismeretlen állapot', $checked($b->get('/users?status=X'), 422));
    });

    $suite->integration('Adatlap: csak az állapotnak megfelelő, sajátnál semmilyen fiókművelet', static function (World $w) use ($checked): void {
        $web = $w->web();
        $own = $web->account('anna', ['admin']);
        $active = $web->account('bela', ['auditor']);
        $inactive = $web->account('cili', ['auditor'], status: 'INACTIVE');
        $b = $web->loggedIn('anna');
        $actions = static function (int $id) use ($b, $checked): array {
            preg_match_all('/data-action="([^"]+)"/', $checked($b->get("/users/{$id}")), $match);

            return $match[1];
        };
        Assert::same([], $actions($own));
        Assert::same(['temporary-password', 'deactivate'], $actions($active));
        Assert::same(['reactivate'], $actions($inactive));
        for ($i = 0; $i < 5; $i++) {
            $web->browser('192.0.2.7')->login('bela', 'rossz');
        }
        Assert::same(['unlock', 'temporary-password', 'deactivate'], $actions($active));
        Assert::contains('Zárolva eddig:', $b->get('/users')->body);

        // A saját szerepkörök nem kapcsolhatók, a másé igen.
        $roles = static fn (int $id): int => preg_match_all('/name="roles"[^>]* disabled/', $b->get("/users/{$id}")->body);
        Assert::same([$w->count('roles'), 0], [$roles($own), $roles($active)]);
    });

    $suite->integration('Ideiglenes jelszó: a kiadás után egyik oldalon sem szerepel, csere előtt nincs menü', static function (World $w) use ($checked, $links): void {
        $web = $w->web();
        $web->account('anna', ['admin']);
        $id = $web->account('bela', ['admin']);
        $b = $web->loggedIn('anna');
        $password = Browser::data($b->post("/api/users/{$id}/temporary-password", ['version' => 1]))['temporary_password'];
        foreach (['/users', "/users/{$id}"] as $path) {
            $html = $checked($b->get($path));
            Assert::contains('Ideiglenes jelszó, ', $html);
            Assert::notContains($password, $html);
        }
        $limited = $web->browser();
        Browser::data($limited->login('bela', $password));
        foreach (['/password', '/m/password'] as $path) {
            $html = $checked($limited->get($path));
            Assert::same([], $links($html), $path);
            Assert::contains('data-logout', $html);
            Assert::contains('legalább 12 karakter', $html);
        }
    });
};
