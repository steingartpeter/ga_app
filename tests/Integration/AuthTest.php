<?php

declare(strict_types=1);

use App\Domain\Shared\ErrorCode;
use App\Domain\User\AuthenticationException;
use App\Domain\User\AuthService;
use App\Domain\User\BcryptHasher;
use App\Domain\User\UserServices;
use Tests\Support\Assert;
use Tests\Support\Browser;
use Tests\Support\Call;
use Tests\Support\CountingHasher;
use Tests\Support\DatabaseCall;
use Tests\Support\Environment;
use Tests\Support\LoginCall;
use Tests\Support\Outcome;
use Tests\Support\PasswordChangeCall;
use Tests\Support\Suite;
use Tests\Support\WebApp;
use Tests\Support\World;

/** Belépés, korlátok, munkamenet és saját jelszó (spec-03, 3.1–3.4). */
return static function (Suite $suite): void {
    $password = WebApp::PASSWORD;
    $audit = static fn (World $w, string $action): array => $w->rows(
        'SELECT user_id, entity_id, new_values FROM audit_log WHERE action = ? ORDER BY id',
        [$action],
    );

    // ---------------------------------------------------------------- Belépés

    $suite->integration('AC-90 A belépés új azonosítót ad, a régi érvénytelen, és naplózott', static function (World $w) use ($password, $audit): void {
        $web = $w->web();
        $id = $web->account('anna', ['admin']);
        $b = $web->browser();
        $b->get('/login');
        $anonymous = $b->cookie;
        $data = Browser::data($b->login('  ANNA ', $password));
        Assert::same(['/', false], [$data['redirect'], $data['password_change_required']]);
        Assert::same($w->column('SELECT id FROM users WHERE username = ?', ['anna'])[0], $data['user_id']);
        $first = $b->cookie;
        Assert::true($first !== $anonymous, 'A belépés nem cserélte az azonosítót.');

        $again = clone $b;
        Browser::data($again->login('anna', $password));
        Assert::true($again->cookie !== $first, 'Az ismételt belépés nem cserélte az azonosítót.');
        Browser::error($b->get('/api/session'), 401, 'UNAUTHENTICATED');
        $anonymousBrowser = $web->browser();
        $anonymousBrowser->cookie = $anonymous;
        Browser::error($anonymousBrowser->get('/api/session'), 401, 'UNAUTHENTICATED');
        Assert::same($id, Browser::data($again->get('/api/session'))['user']['id']);

        Assert::same([[$id, $id], [$id, $id]], array_map(
            static fn (array $row): array => [$row['user_id'], $row['entity_id']],
            $audit($w, 'auth.login'),
        ));
        Assert::true($w->column('SELECT last_login_at FROM users')[0] !== null, 'Hiányzó utolsó belépés.');
    });

    $suite->integration('AC-90 A böngésző által kitalált azonosító belépéskor sem válik érvényessé', static function (World $w) use ($password): void {
        $web = $w->web();
        $web->account('anna', ['admin']);
        $b = $web->browser();
        $b->cookie = str_repeat('a', 64);
        $b->get('/login');
        Browser::data($b->login('anna', $password));
        Assert::true($b->cookie !== str_repeat('a', 64), 'Az azonosítót a kiszolgálónak kell adnia.');
        Assert::same(1, count($web->sessionFiles()));
    });

    $suite->integration('AC-91 Létező, nem létező és inaktív név azonos választ kap, egy-egy ellenőrzéssel', static function (World $w) use ($password, $audit): void {
        $web = $w->web();
        $web->account('anna', ['admin']);
        $web->account('kilepett', ['admin'], status: 'INACTIVE');
        $answers = [];
        foreach ([['anna', 'rossz'], ['nincs', 'rossz'], ['kilepett', 'rossz'], ['kilepett', $password], ['', ''],
            ['árvíztűrő név', 'rossz'], ['nincs', str_repeat('x', 500)]] as [$name, $attempt]) {
            $before = $web->hasher->verified;
            $response = $web->browser()->login($name, $attempt);
            Assert::same(1, $web->hasher->verified - $before, "Jelszóellenőrzések száma ({$name})");
            Browser::error($response, 401, 'LOGIN_FAILED');
            $answers[] = [$response->status, $response->body, $response->headers];
        }
        Assert::same(1, count(array_unique($answers, SORT_REGULAR)), 'A válaszok eltérnek');
        // Az ismeretlen név helyére írt szöveg nem kerül naplóba.
        Assert::notContains('árvíztűrő', json_encode($audit($w, 'auth.login_failed'), JSON_UNESCAPED_UNICODE));
        Assert::notContains('árvíztűrő', $web->log());
    });

    $suite->integration('AC-92 Az 5. hiba 15 percre zárol, közben a helyes jelszó sem jó', static function (World $w) use ($password, $audit): void {
        $web = $w->web();
        $web->account('anna', ['admin']);
        $b = $web->browser();
        foreach (['anna', 'nincs'] as $name) {
            for ($i = 1; $i <= 5; $i++) {
                Browser::error($b->login($name, 'rossz'), 401, 'LOGIN_FAILED');
            }
            $verified = $web->hasher->verified;
            $response = $b->login($name, $password);
            Assert::same(900, Browser::error($response, 429, 'LOGIN_LOCKED')['details']['retry_after_seconds']);
            Assert::same('900', $response->headers['Retry-After']);
            Assert::same($verified, $web->hasher->verified, 'Zárolás alatt nem futhat jelszóellenőrzés.');
        }
        Assert::same(2, count($audit($w, 'auth.lock')));

        // A zárolás alatti próbálkozás nem hosszabbít.
        $web->clock->advance('14 minutes 59 seconds');
        Browser::error($b->login('anna', $password), 429, 'LOGIN_LOCKED');
        $web->clock->advance('1 second');
        Browser::data($b->login('anna', $password));
    });

    $suite->integration('AC-92 Az admin feloldása után a belépés sikerül', static function (World $w) use ($password): void {
        $web = $w->web();
        $web->account('admin.a', ['admin']);
        $id = $web->account('anna', ['auditor']);
        $admin = $web->loggedIn('admin.a');
        $b = $web->browser();
        for ($i = 1; $i <= 5; $i++) {
            $b->login('anna', 'rossz');
        }
        Browser::error($b->login('anna', $password), 429, 'LOGIN_LOCKED');
        Assert::true(Browser::data($admin->get("/api/users/{$id}"))['locked_until'] !== null, 'A zárolás nem látszik.');
        Assert::same(null, Browser::data($admin->post("/api/users/{$id}/unlock"))['locked_until']);
        Browser::data($b->login('anna', $password));
    });

    $suite->integration('AC-92 A sikeres belépés és 15 hibamentes perc nullázza a számlálót', static function (World $w) use ($password): void {
        $web = $w->web();
        $web->account('anna', ['admin']);
        $b = $web->browser();
        $fail = static function (int $times) use ($b): void {
            for ($i = 1; $i <= $times; $i++) {
                Browser::error($b->login('anna', 'rossz'), 401, 'LOGIN_FAILED');
            }
        };
        $fail(4);
        Browser::data($b->login('anna', $password));
        $fail(4);
        $web->clock->advance('15 minutes');
        $fail(4);
        Browser::data($b->login('anna', $password));
    });

    $suite->integration('AC-93 20 egyszerre küldött hibás próbálkozásból legfeljebb 5 jut el az ellenőrzésig', static function (World $w): void {
        $w->web()->account('anna', ['admin']);
        $workers = [];
        for ($i = 1; $i <= 20; $i++) {
            // Külön címek: csak a név korlátja számít.
            $workers[] = $w->worker(new LoginCall('anna', 'rossz', "192.0.2.{$i}"));
        }
        array_map(static fn ($worker) => $worker->go(), $workers);
        $results = [];
        $verified = 0;
        foreach ($workers as $worker) {
            $outcome = $worker->outcome();
            $outcome->assertSuccess();
            $results[] = $outcome->result[0];
            $verified += $outcome->result[1];
        }
        sort($results);
        Assert::same([...array_fill(0, 5, 'hibás'), ...array_fill(0, 15, 'zárolt')], $results);
        Assert::same(5, $verified, 'Jelszóellenőrzések száma');
    });

    $suite->integration('AC-94 Egy címről 15 perc alatt 30 hibás próbálkozás engedett, más címről a belépés sikerül', static function (World $w) use ($password): void {
        $web = $w->web();
        $web->account('anna', ['admin']);
        $b = $web->browser('192.0.2.7');
        for ($i = 1; $i <= 30; $i++) {
            // A sikeres belépés nem nullázhatja a cím számlálóját.
            $i % 10 === 0 && Browser::data($b->login('anna', $password));
            Browser::error($b->login("nev{$i}", 'rossz'), 401, 'LOGIN_FAILED');
            $web->clock->advance('10 seconds');
        }
        Browser::error($b->login('anna', $password), 429, 'LOGIN_LOCKED');
        Browser::data($web->browser('192.0.2.8')->login('anna', $password));
        // Az első hiba 15 perce volt: egy hely felszabadult, de csak egy.
        $web->clock->advance('10 minutes');
        Browser::error($b->login('uj1', 'rossz'), 401, 'LOGIN_FAILED');
        Browser::error($b->login('uj2', 'rossz'), 429, 'LOGIN_LOCKED');
    });

    $suite->integration('AC-95 Külső vagy ismeretlen visszatérési cím helyett a kezdőlap jön', static function (World $w) use ($password): void {
        $web = $w->web();
        $web->account('anna', ['admin']);
        foreach (['https://pelda.test/', '//pelda.test', '/\\pelda.test', '/users/../x', "/users\r\nX: y", 'javascript:alert(1)',
            '/nincs-ilyen', '/api/users', '/login', '/users?x=//pelda.test', "/users\n"] as $target) {
            Assert::same('/', Browser::data($web->browser()->login('anna', $password, 'desktop', $target))['redirect'], $target);
            Assert::contains('data-return-to=""', $web->browser()->get('/login?return=' . rawurlencode($target))->body);
        }
        Assert::same('/users/12', Browser::data($web->browser()->login('anna', $password, 'desktop', '/users/12'))['redirect']);
        Assert::same('/m', Browser::data($web->browser()->login('anna', $password, 'mobile', '//x'))['redirect']);
    });

    // ---------------------------------------------------------------- Munkamenet

    foreach (['desktop' => 30, 'mobile' => 60] as $surface => $minutes) {
        $suite->integration("AC-96 Tétlenségi lejárat: {$surface}, {$minutes} perc", static function (World $w) use ($surface, $minutes): void {
            $web = $w->web();
            $web->account('anna', ['admin']);
            $almost = ($minutes - 1) . ' minutes';
            $b = $web->loggedIn('anna', $surface);
            $web->clock->advance($almost);
            Browser::data($b->get('/api/session'));
            $web->clock->advance($almost);
            Browser::data($b->get('/api/session'), 200);
            $web->clock->advance("{$minutes} minutes");
            Browser::error($b->get('/api/session'), 401, 'UNAUTHENTICATED');
            Assert::same([], $web->sessionFiles(), 'A lejárt munkamenet a kiszolgálón maradt');

            $b = $web->loggedIn('anna', $surface);
            $web->clock->advance($almost);
            Browser::data($b->get('/api/session', ['X-Background-Refresh' => '1']));
            $web->clock->advance('1 minute');
            Browser::error($b->get('/api/session'), 401, 'UNAUTHENTICATED');
        });
    }

    $suite->integration('AC-97 A belépéstől számított 12 óra után folyamatos használat mellett is lejár', static function (World $w) use ($password): void {
        $web = $w->web();
        $web->account('anna', ['admin']);
        $b = $web->loggedIn('anna');
        for ($i = 1; $i < 36; $i++) {
            $web->clock->advance('20 minutes');
            Browser::data($b->get('/api/session'));
            // A saját jelszócsere sem kezd új 12 órát.
            $i === 18 && Browser::data($b->post('/api/password', ['current_password' => $password, 'new_password' => 'masik hosszu jelmondat']));
        }
        $web->clock->advance('20 minutes');
        Browser::error($b->get('/api/session'), 401, 'UNAUTHENTICATED');
    });

    $suite->integration('AC-99 Kilépés után a korábbi süti nem használható', static function (World $w) use ($audit): void {
        $web = $w->web();
        $id = $web->account('anna', ['admin']);
        $b = $web->loggedIn('anna');
        $old = clone $b;
        $response = $b->post('/api/logout');
        Assert::same('/login', Browser::data($response)['redirect']);
        Assert::contains('Max-Age=0', $response->headers['Set-Cookie']);
        Assert::same([], $web->sessionFiles());
        Browser::error($old->get('/api/session'), 401, 'UNAUTHENTICATED');
        Assert::same([$id], array_column($audit($w, 'auth.logout'), 'user_id'));
    });

    $suite->integration('AC-100 Lejárt munkamenet után az azonos kérésazonosítójú mozgás egyszer könyvelődik (szolgáltatásszint)', static function (World $w): void {
        $web = $w->web();
        $w->example();
        $id = $web->account('dolgozo', ['warehouse_worker']);
        $b = $web->loggedIn('dolgozo', 'mobile');
        $call = new Call($web->actor($id), 'putAway', ['R', 'P-1', 10, 'A'], Call::newRequestId());
        // Az első küldés könyvelődik, de a válasza elveszik; mire a dolgozó ismétli, a munkamenet lejárt.
        $first = $w->run($call)->toArray();
        $web->clock->advance('61 minutes');
        Browser::error($b->get('/api/session'), 401, 'UNAUTHENTICATED');
        // Az oldalon maradt token az újbóli belépéshez még jó: a felület helyben kérheti a jelszót.
        Browser::data($b->login('dolgozo', WebApp::PASSWORD, 'mobile'));
        Assert::same($first, $w->run($call->by($web->actor($id)))->toArray());
        Assert::same(1, $w->count('processed_requests', "request_id = '{$call->requestId->value}'"));
        Assert::same([50, 30], $w->stock($w->column("SELECT id FROM items WHERE item_number = 'P-1'")[0], 'A'));
    });

    $suite->integration('Egy felhasználó több eszközön dolgozhat, és a kérés közben a munkamenet nem zárolt', static function (World $w): void {
        $web = $w->web();
        $web->account('anna', ['admin']);
        [$first, $second] = [$web->loggedIn('anna'), $web->loggedIn('anna', 'mobile')];
        $files = $web->sessionFiles();
        Assert::same(2, count($files));
        $checked = 0;
        $w->environment->hook->after = static function () use ($files, &$checked): void {
            foreach ($files as $file) {
                $handle = fopen($file, 'r+b');
                Assert::true(flock($handle, LOCK_EX | LOCK_NB), 'Adatbázis-művelet közben zárolt munkamenet.');
                fclose($handle);
                $checked++;
            }
        };
        Browser::data($first->get('/api/users'));
        Browser::data($second->get('/api/session'));
        Assert::true($checked > 0, 'Az ellenőrzés nem futott.');
    });

    $suite->integration('A munkamenetfájl 0600 jogú, nem árulja el az azonosítót, és csak azonosítót tárol jogok nélkül', static function (World $w): void {
        $web = $w->web();
        $id = $web->account('anna', ['admin']);
        $b = $web->loggedIn('anna');
        [$file] = $web->sessionFiles();
        Assert::same(0600, fileperms($file) & 0777);
        Assert::notContains($b->cookie, $file . file_get_contents($file));
        $data = json_decode(file_get_contents($file), true);
        Assert::same(['user_id', 'security_version', 'surface', 'logged_in_at', 'last_activity_at'], array_keys($data));
        Assert::same($id, $data['user_id']);

        // 12 óra után a következő belépés a magára hagyott fájlt is törli.
        $web->clock->advance('12 hours');
        $web->loggedIn('anna');
        Assert::true(!is_file($file), 'A lejárt fájl megmaradt.');
        // A sérült fájl nem ad belépést.
        $b = $web->loggedIn('anna');
        foreach ($web->sessionFiles() as $path) {
            file_put_contents($path, '{"user_id":"1"}');
        }
        Browser::error($b->get('/api/session'), 401, 'UNAUTHENTICATED');
    });

    // ---------------------------------------------------------------- Jelszó

    $suite->integration('AC-101 Ideiglenes jelszóval csak a jelszócsere és a kilépés érhető el', static function (World $w): void {
        $web = $w->web();
        $web->account('admin.a', ['admin']);
        $temporary = Browser::data($web->loggedIn('admin.a')->post('/api/users', [
            'username' => 'uj.admin', 'display_name' => 'Új Admin', 'roles' => ['admin'], 'owner_ids' => [],
        ]), 201)['temporary_password'];
        $b = $web->browser();
        $data = Browser::data($b->login('uj.admin', $temporary, 'desktop', '/users'));
        Assert::same([true, '/password?return=%2Fusers'], [$data['password_change_required'], $data['redirect']]);

        $allowed = [];
        foreach ($web->http->router->routes() as $route) {
            if ($route->access->isPublic) {
                continue;
            }
            if ($route->access->withTemporaryPassword) {
                $allowed[] = "{$route->method} {$route->pattern}";
                continue;
            }
            $response = $b->send($route->method, str_replace('{id}', '1', $route->pattern), []);
            if (str_starts_with($route->pattern, '/api/')) {
                Browser::error($response, 403, 'PASSWORD_CHANGE_REQUIRED');
            } else {
                Assert::same(303, $response->status);
                Assert::contains('/password', $response->headers['Location']);
            }
        }
        sort($allowed);
        Assert::same(['GET /m/password', 'GET /password', 'POST /api/logout', 'POST /api/password'], $allowed);

        Assert::contains('ideiglenes', $b->get('/password')->body);
        Browser::error($b->post('/api/password', ['current_password' => $temporary, 'new_password' => $temporary]), 422, 'PASSWORD_NOT_ALLOWED');
        Assert::same('/users', Browser::data($b->post('/api/password', [
            'current_password' => $temporary, 'new_password' => 'sajat hosszu jelmondat', 'return_to' => '/users',
        ]))['redirect']);
        Browser::data($b->get('/api/users'));
        Browser::error($web->browser()->login('uj.admin', $temporary), 401, 'LOGIN_FAILED');
    });

    $suite->integration('AC-102 A 72 óránál régebbi ideiglenes jelszó a hibás jelszó válaszát adja', static function (World $w): void {
        $web = $w->web();
        $web->account('admin.a', ['admin']);
        $id = $web->account('anna', ['auditor']);
        $temporary = Browser::data($web->loggedIn('admin.a')->post("/api/users/{$id}/temporary-password", ['version' => 1]))['temporary_password'];
        $web->clock->advance('71 hours 59 minutes');
        $b = $web->browser();
        Browser::data($b->login('anna', $temporary));
        // A lejárat a már belépett, de jelszót még nem cserélt felhasználót is kilépteti.
        $web->clock->advance('1 minute');
        Browser::error($b->post('/api/password', ['current_password' => $temporary, 'new_password' => 'sajat hosszu jelmondat']), 401, 'UNAUTHENTICATED');
        $expired = $web->browser()->login('anna', $temporary);
        $wrong = $web->browser()->login('anna', 'rossz');
        Assert::same([$wrong->status, $wrong->body], [$expired->status, $expired->body]);
        Browser::error($expired, 401, 'LOGIN_FAILED');
    });

    $suite->integration('AC-103 A szabálytalan új jelszó érthető indokkal elutasított', static function (World $w) use ($password): void {
        $web = $w->web();
        $web->account('anna.kis', ['admin']);
        $b = $web->loggedIn('anna.kis');
        $before = $w->snapshot();
        foreach ([
            'legalább 12 karakter' => 'tizenegy-ka',
            'túl hosszú' => str_repeat('ő', 36) . 'x',
            'felhasználónevet' => 'ez ANNA.KIS jelszava',
            'túl gyakori' => 'RaktarVezeto123',
            'nem egyezhet a jelenlegivel' => $password,
        ] as $reason => $new) {
            $response = $b->post('/api/password', ['current_password' => $password, 'new_password' => $new]);
            Assert::contains($reason, Browser::error($response, 422, 'PASSWORD_NOT_ALLOWED')['message']);
        }
        $w->assertUnchanged($before, 'Az elutasított jelszócsere változást hagyott');
        Browser::data($b->post('/api/password', ['current_password' => $password, 'new_password' => str_repeat('ő', 36)]));
        Browser::data($web->browser()->login('anna.kis', str_repeat('ő', 36)));
        // Az ékezetes betű összetett alakja ugyanaz a jelszó; a levágott vagy toldott nem.
        Browser::data($web->browser()->login('anna.kis', str_repeat("o\u{30B}", 36)));
        Browser::error($web->browser()->login('anna.kis', str_repeat('ő', 36) . 'x'), 401, 'LOGIN_FAILED');
    });

    $suite->integration('AC-104 Saját jelszócserénél az aktuális eszköz bent marad, a másik nem', static function (World $w) use ($password): void {
        $web = $w->web();
        $web->account('anna', ['admin']);
        [$here, $there] = [$web->loggedIn('anna'), $web->loggedIn('anna', 'mobile')];
        $old = clone $here;
        Browser::data($here->post('/api/password', ['current_password' => $password, 'new_password' => 'masik hosszu jelmondat']));
        Assert::true($here->cookie !== $old->cookie, 'Az azonosító nem cserélődött.');
        Browser::data($here->get('/api/session'));
        Browser::error($old->get('/api/session'), 401, 'UNAUTHENTICATED');
        Browser::error($there->get('/api/session'), 401, 'UNAUTHENTICATED');
    });

    $suite->integration('A hibás jelenlegi jelszó a belépési korlátba számít, de nem léptet ki', static function (World $w) use ($password): void {
        $web = $w->web();
        $web->account('anna', ['admin']);
        $b = $web->loggedIn('anna');
        $change = static fn (string $current): \App\Core\Response => $b->post(
            '/api/password',
            ['current_password' => $current, 'new_password' => 'masik hosszu jelmondat'],
        );
        for ($i = 1; $i <= 5; $i++) {
            Browser::error($change('rossz'), 422, 'PASSWORD_INCORRECT');
        }
        Browser::error($change($password), 429, 'LOGIN_LOCKED');
        Browser::error($web->browser()->login('anna', $password), 429, 'LOGIN_LOCKED');
        Browser::data($b->get('/api/session'));
        $web->clock->advance('15 minutes');
        Browser::data($change($password));
    });

    $suite->integration('AC-105 Jelszó, lenyomat és munkamenet-azonosító nem kerül naplóba', static function (World $w) use ($password): void {
        $web = $w->web();
        $web->account('admin.a', ['admin']);
        $secrets = [$password, 'elgepelt-jelszo', 'nev-helyere-irt-jelszo', 'sajat hosszu jelmondat'];
        $admin = $web->loggedIn('admin.a');
        $created = Browser::data($admin->post('/api/users', [
            'username' => 'uj.kollega', 'display_name' => 'Új Kolléga', 'roles' => ['auditor'], 'owner_ids' => [],
        ]), 201);
        $id = $created['user']['id'];
        $secrets[] = $created['temporary_password'];
        $b = $web->browser();
        $b->login('nev-helyere-irt-jelszo', 'elgepelt-jelszo');
        for ($i = 1; $i <= 5; $i++) {
            $b->login('uj.kollega', 'elgepelt-jelszo');
        }
        $admin->post("/api/users/{$id}/unlock");
        Browser::data($b->login('uj.kollega', $created['temporary_password']));
        $secrets[] = $b->cookie;
        $b->post('/api/password', ['current_password' => 'elgepelt-jelszo', 'new_password' => 'sajat hosszu jelmondat']);
        Browser::data($b->post('/api/password', ['current_password' => $created['temporary_password'], 'new_password' => 'sajat hosszu jelmondat']));
        $secrets[] = $b->cookie;
        $secrets[] = $b->csrf;
        Browser::data($b->post('/api/logout'));
        $version = 1;
        foreach (['temporary-password', 'deactivate', 'reactivate'] as $action) {
            $data = Browser::data($admin->post("/api/users/{$id}/{$action}", ['version' => $version++]));
            isset($data['temporary_password']) && $secrets[] = $data['temporary_password'];
            array_push($secrets, ...$w->column('SELECT password_hash FROM users'));
        }
        // Váratlan hiba belépés közben is naplósort ír.
        $w->environment->hook->after = static function (string $sql): void {
            str_contains($sql, 'INSERT INTO audit_log') && throw new RuntimeException('Próbahiba');
        };
        $response = $web->browser()->login('admin.a', $password);
        $w->environment->hook->after = null;
        Browser::error($response, 500, 'INTERNAL_ERROR');
        $secrets[] = $admin->cookie;

        $text = json_encode($w->rows('SELECT * FROM audit_log'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . $web->log();
        Assert::contains('Próbahiba', $text);
        foreach (['auth.login', 'auth.login_failed', 'auth.lock', 'auth.logout', 'auth.password_change', 'auth.password_change_failed',
            'user.create', 'user.unlock', 'user.issue_password', 'user.change_status'] as $action) {
            Assert::contains("\"{$action}\"", $text);
        }
        foreach ($secrets as $secret) {
            Assert::notContains($secret, $text, 'Titok a naplóban');
        }
        Assert::notContains('nev-helyere-irt-jelszo', json_encode($w->rows('SELECT * FROM login_attempts')));
    });

    $suite->integration('A régi számlálósorok törlődnek, a frissek nem', static function (World $w) use ($password): void {
        $web = $w->web();
        $web->account('anna', ['admin']);
        $web->browser('192.0.2.50')->login('regi', 'rossz');
        $web->clock->advance('25 hours');
        $web->browser('192.0.2.51')->login('friss', 'rossz');
        Browser::data($web->browser('192.0.2.52')->login('anna', $password));
        // Marad: a friss név és címe, és a sikeres belépés címének nullás sora.
        Assert::same(3, $w->count('login_attempts'));
    });

    // ---------------------------------------------------------------- Párhuzamos admin-művelet

    foreach (['temporary-password' => 'új ideiglenes jelszó', 'deactivate' => 'inaktiválás'] as $action => $title) {
        /** A külön folyamat a lenyomat kiolvasása után megáll; az admin művelete ekkor fut le, majd a folyamat folytatja. */
        $interrupted = static function (World $w, int $id, DatabaseCall $call) use ($action): Outcome {
            $admin = $w->web()->loggedIn('admin.a');
            $worker = $w->worker($call, 'password_hash FROM users WHERE username');
            $worker->go();
            $worker->waitUntilPaused();
            Browser::data($admin->post("/api/users/{$id}/{$action}", ['version' => 1]));
            $worker->go();

            return $worker->outcome();
        };

        $suite->integration("Belépés közben kiadott módosítás érvényesül: {$title}", static function (World $w) use ($interrupted, $password, $audit): void {
            $web = $w->web();
            $web->account('admin.a', ['admin']);
            $id = $web->account('anna', ['auditor']);
            $outcome = $interrupted($w, $id, new LoginCall('anna', $password));
            $outcome->assertSuccess();
            Assert::same(['hibás', 1], $outcome->result);
            Assert::true(!in_array($id, array_column($audit($w, 'auth.login'), 'entity_id'), true), 'A belépés sikeresként naplózott.');
            Assert::same([$id], array_column($audit($w, 'auth.login_failed'), 'entity_id'));
        });

        $suite->integration("Jelszócsere közben kiadott módosítás érvényesül: {$title}", static function (World $w) use ($interrupted, $password, $audit): void {
            $web = $w->web();
            $web->account('admin.a', ['admin']);
            $id = $web->account('anna', ['auditor']);
            $new = 'masik hosszu jelmondat';
            $interrupted($w, $id, new PasswordChangeCall($id, 1, $password, $new))->assertRefused(ErrorCode::Unauthenticated);
            Assert::same([], $audit($w, 'auth.password_change'));
            Assert::same([2], $w->column('SELECT security_version FROM users WHERE id = ?', [$id]));
            Browser::error($web->browser()->login('anna', $new), 401, 'LOGIN_FAILED');
        });
    }

    // ---------------------------------------------------------------- Jelszóköltség

    $cost = static fn (World $w): int => password_get_info($w->column("SELECT password_hash FROM users WHERE username = 'anna'")[0])['options']['cost'];
    $stronger = static fn (World $w): AuthService => UserServices::create(
        $w->environment->app,
        Environment::config(),
        $w->web()->clock,
        new CountingHasher($w->environment->app, 5),
    )->auth;

    $suite->integration('A költség emelése után a sikeres belépés erősíti a lenyomatot, a munkamenetek maradnak', static function (World $w) use ($password, $cost, $stronger): void {
        $web = $w->web();
        $web->account('anna', ['admin']);
        $b = $web->loggedIn('anna');
        Assert::throws(AuthenticationException::class, static fn (): mixed => $stronger($w)->login('anna', 'rossz', '192.0.2.1'));
        Assert::same(4, $cost($w), 'Hibás belépés nem cserélhet lenyomatot');
        Assert::same(1, $stronger($w)->login('anna', $password, '192.0.2.1')->user->securityVersion);
        Assert::same(5, $cost($w));
        Browser::data($b->get('/api/session'));
        // Kisebb beállított költség nem gyengíti a lenyomatot, és a jelszó változatlan.
        Browser::data($web->browser()->login('anna', $password));
        Assert::same(5, $cost($w));
    });

    $suite->integration('Párhuzamos belépés közben erősített lenyomat nem okoz téves elutasítást', static function (World $w) use ($password, $cost, $stronger): void {
        $id = $w->web()->account('anna', ['admin']);
        $calls = [new LoginCall('anna', $password), new PasswordChangeCall($id, 1, $password, 'masik hosszu jelmondat')];
        foreach ($calls as $call) {
            $w->sql('UPDATE users SET password_hash = ? WHERE id = ?', [(new BcryptHasher(4))->hash($password), $id]);
            $worker = $w->worker($call, 'password_hash FROM users WHERE username');
            $worker->go();
            $worker->waitUntilPaused();
            $stronger($w)->login('anna', $password, '192.0.2.2');
            Assert::same(5, $cost($w));
            $worker->go();
            $worker->outcome()->assertSuccess();
            $call instanceof LoginCall && Assert::same(['ok', 1], $worker->outcome()->result);
        }
        Assert::same(['auth.login', 'auth.login', 'auth.login', 'auth.password_change'], $w->column('SELECT action FROM audit_log ORDER BY action'));
    });

    // ---------------------------------------------------------------- Hálózati cím

    $suite->integration('A cím korlátjának betelése egyetlen naplósor', static function (World $w) use ($audit): void {
        $web = $w->web();
        $b = $web->browser('192.0.2.7');
        for ($i = 1; $i <= 29; $i++) {
            $b->login("nev{$i}", 'rossz');
        }
        Assert::same([], $audit($w, 'auth.address_lock'));
        Browser::error($b->login('nev30', 'rossz'), 401, 'LOGIN_FAILED');
        for ($i = 31; $i <= 40; $i++) {
            Browser::error($b->login("nev{$i}", 'rossz'), 429, 'LOGIN_LOCKED');
        }
        $rows = $audit($w, 'auth.address_lock');
        Assert::same(1, count($rows));
        Assert::same([null, null, ['address' => '192.0.2.7']], [$rows[0]['user_id'], $rows[0]['entity_id'], json_decode($rows[0]['new_values'], true)]);
    });

    $suite->integration('IPv6: a korlát az első 64 bitre szól, a naplóban a teljes cím áll', static function (World $w) use ($audit): void {
        $web = $w->web();
        for ($i = 1; $i <= 30; $i++) {
            Browser::error($web->browser('2001:db8:0:1::' . dechex($i))->login("nev{$i}", 'rossz'), 401, 'LOGIN_FAILED');
        }
        Browser::error($web->browser('2001:db8:0:1:ffff::1')->login('uj', 'rossz'), 429, 'LOGIN_LOCKED');
        Browser::error($web->browser('2001:db8:0:2::1')->login('uj', 'rossz'), 401, 'LOGIN_FAILED');
        Assert::contains('"2001:db8:0:1::1e"', $audit($w, 'auth.address_lock')[0]['new_values']);
        // Az IPv6-ba csomagolt IPv4 ugyanaz a cím, mint az IPv4, és nem esik közös 64 bites tartományba a többivel.
        for ($i = 1; $i <= 30; $i++) {
            Browser::error($web->browser($i % 2 === 0 ? '192.0.2.7' : '::ffff:192.0.2.7')->login("masik{$i}", 'rossz'), 401, 'LOGIN_FAILED');
        }
        Browser::error($web->browser('192.0.2.7')->login('uj2', 'rossz'), 429, 'LOGIN_LOCKED');
        Browser::error($web->browser('::ffff:192.0.2.8')->login('uj2', 'rossz'), 401, 'LOGIN_FAILED');
    });
};
