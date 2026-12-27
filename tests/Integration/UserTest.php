<?php

declare(strict_types=1);

use App\Domain\Shared\ErrorCode;
use App\Domain\User\AuthenticationException;
use App\Domain\User\Permission;
use Tests\Support\Assert;
use Tests\Support\Browser;
use Tests\Support\Call;
use Tests\Support\Suite;
use Tests\Support\WebApp;
use Tests\Support\World;

/** Felhasználók kezelése és az első admin (spec-03, 3.5). */
return static function (Suite $suite): void {
    /** @return array{int, int, Browser} két admin és az első böngészője */
    $admins = static function (World $w): array {
        $web = $w->web();

        return [$web->account('admin.a', ['admin']), $web->account('admin.b', ['admin']), $web->loggedIn('admin.a')];
    };
    $body = static fn (int $version, array $changes = []): array => $changes + [
        'version' => $version, 'display_name' => 'Név', 'roles' => ['auditor'], 'owner_ids' => [],
    ];
    $update = static fn (World $w, int $by, int $target, array $roles): Call => new Call(
        $w->web()->actor($by),
        'updateUser',
        [$target, 1, 'Név', $roles, []],
        null,
    );
    $deactivate = static fn (World $w, int $by, int $target): Call => new Call(
        $w->web()->actor($by),
        'deactivateUser',
        [$target, 1],
        null,
    );

    $suite->integration('Felvétel, adatlap, lista és szűrés', static function (World $w) use ($admins): void {
        [, , $b] = $admins($w);
        $owner = $w->owner('T1');
        $created = Browser::data($b->post('/api/users', [
            'username' => ' Uj.Kollega ', 'display_name' => 'Új Kolléga', 'roles' => ['purchaser', 'auditor'], 'owner_ids' => [$owner],
        ]), 201);
        $id = $created['user']['id'];
        Assert::same(
            ['uj.kollega', 'Új Kolléga', 'ACTIVE', ['auditor', 'purchaser'], [$owner], 1],
            array_map(static fn (string $key): mixed => $created['user'][$key], ['username', 'display_name', 'status', 'roles', 'owner_ids', 'version']),
        );
        Assert::same($created['expires_at'], $created['user']['temporary_password_expires_at']);
        Assert::same($created['user'], Browser::data($b->get("/api/users/{$id}")));

        $names = static fn (string $query): array => array_column(Browser::data($b->get("/api/users{$query}"))['users'], 'username');
        Assert::same(['admin.a', 'admin.b', 'uj.kollega'], $names(''));
        Assert::same(['admin.b'], $names('?page=2&size=1'));
        Assert::same(['uj.kollega'], $names('?q=koll%C3%A9ga'));
        Assert::same([], $names('?q=%25'));
        Assert::same([], $names('?status=INACTIVE'));
        Assert::same(3, Browser::data($b->get('/api/users?size=1'))['total']);
        Assert::same([['id' => $owner, 'code' => 'T1', 'name' => 'T1 Kitalált Kft.', 'status' => 'ACTIVE']], Browser::data($b->get('/api/users/options'))['owners']);

        Browser::error($b->post('/api/users', [
            'username' => 'UJ.KOLLEGA', 'display_name' => 'Másik', 'roles' => ['auditor'], 'owner_ids' => [],
        ]), 409, 'USERNAME_EXISTS');
        Browser::error($b->get('/api/users/999999999'), 404, 'USER_NOT_FOUND');
    });

    $suite->integration('Hibás bemenet 422, és semmi nem változik', static function (World $w) use ($admins): void {
        [, $other, $b] = $admins($w);
        $before = $w->snapshot();
        $valid = ['username' => 'uj.kollega', 'display_name' => 'Név', 'roles' => ['auditor'], 'owner_ids' => []];
        foreach ([
            ['username' => 'ab'], ['username' => 'árpád'], ['username' => 'két szó'], ['username' => 'ｕｓｅｒ'], ['username' => 5],
            ['display_name' => ' '], ['display_name' => str_repeat('x', 191)], ['roles' => 'admin'], ['roles' => [1]],
            ['roles' => ['nincs']], ['roles' => []], ['owner_ids' => ['1']], ['owner_ids' => [999_999_999]], ['owner_ids' => ['a' => 1]],
        ] as $change) {
            Assert::same(422, $b->post('/api/users', $change + $valid)->status, json_encode($change));
        }
        foreach (['?status=X', '?page=0', '?page=x', '?size=201', '?q[]=1', '?q=%FF'] as $query) {
            Browser::error($b->get("/api/users{$query}"), 422, 'INVALID_INPUT');
        }
        Browser::error($b->post("/api/users/{$other}/deactivate"), 422, 'INVALID_INPUT');
        $w->assertUnchanged($before, 'A hibás bemenet változást hagyott');
    });

    foreach (['szerepkör' => ['roles' => ['trouble_shooter']], 'tulajdonos' => ['owner_ids' => true], 'állapot' => null] as $what => $change) {
        $suite->integration("AC-98 A módosított felhasználó következő kérése 401: {$what}", static function (World $w) use ($admins, $body, $change): void {
            [, , $b] = $admins($w);
            $web = $w->web();
            $id = $web->account('anna', ['auditor']);
            [$user, $mobile] = [$web->loggedIn('anna'), $web->loggedIn('anna', 'mobile')];
            if (($change['owner_ids'] ?? null) === true) {
                $change['owner_ids'] = [$w->owner('T1')];
            }
            Browser::data($change === null
                ? $b->post("/api/users/{$id}/deactivate", ['version' => 1])
                : $b->send('PUT', "/api/users/{$id}", $body(1, $change)));
            Browser::error($user->get('/api/session'), 401, 'UNAUTHENTICATED');
            Browser::error($mobile->get('/api/session'), 401, 'UNAUTHENTICATED');
            if ($change === null) {
                Browser::data($b->post("/api/users/{$id}/reactivate", ['version' => 2]));
                Browser::error($user->get('/api/session'), 401, 'UNAUTHENTICATED');
            }
            Browser::data($user->login('anna', WebApp::PASSWORD));
        });
    }

    $suite->integration('A megjelenített név módosítása nem léptet ki, a kérés jogai mindig frissek', static function (World $w) use ($admins, $body): void {
        [, , $b] = $admins($w);
        $id = $w->web()->account('anna', ['auditor']);
        $user = $w->web()->loggedIn('anna');
        Assert::same(2, Browser::data($b->send('PUT', "/api/users/{$id}", $body(1)))['version']);
        Assert::same(['stock.view_all'], Browser::data($user->get('/api/session'))['permissions']);
        // Jog migrációval is változhat: a belépett felhasználónál azonnal érvényes.
        $w->sql('DELETE FROM user_roles WHERE user_id = ?', [$id]);
        Assert::same([], Browser::data($user->get('/api/session'))['permissions']);
        // Változatlan mentés nem lépteti a változatszámot, és nem ír naplót.
        $w->sql('INSERT INTO user_roles SELECT ?, id FROM roles WHERE code = ?', [$id, 'auditor']);
        $before = $w->snapshot();
        Browser::data($b->send('PUT', "/api/users/{$id}", $body(2)));
        $w->assertUnchanged($before, 'A változatlan mentés írt');
    });

    $suite->integration('A jogok szerepkörönként összeadódnak, a tulajdonosok az adatbázisból jönnek', static function (World $w): void {
        [$t1, $t2] = [$w->owner('T1'), $w->owner('T2')];
        $actor = $w->web()->actor($w->web()->account('anna', ['purchaser', 'warehouse_worker'], [$t1]));
        Assert::true($actor->can(Permission::ItemManage) && $actor->can(Permission::TransferConfirm), 'Hiányzó jog.');
        Assert::true(!$actor->can(Permission::UserManage), 'Többletjog.');
        Assert::same([true, false], [$actor->canManageItemsOf($t1), $actor->canManageItemsOf($t2)]);
    });

    $suite->integration('AC-107 Az utolsó aktív admin nem inaktiválható, és a szerepköre nem vehető el', static function (World $w) use ($admins, $body): void {
        [$a, $b, $browser] = $admins($w);
        $web = $w->web();
        // Kezelő jog admin szerepkör nélkül csak így állítható elő: a kérő nem számít adminnak.
        Browser::data($browser->post("/api/users/{$b}/deactivate", ['version' => 1]));
        $manager = $web->actor($a);
        $outsider = new \App\Domain\User\Actor($web->account('kezelo', ['auditor']), [Permission::UserManage]);
        foreach ([['deactivateUser', [$a, 1]], ['updateUser', [$a, 1, 'Név', ['auditor'], []]]] as [$method, $arguments]) {
            $w->refused(ErrorCode::LastAdmin, new Call($outsider, $method, $arguments, null));
            $w->refused(ErrorCode::OwnAccount, new Call($manager, $method, $arguments, null));
        }
        Browser::error($browser->send('PUT', "/api/users/{$a}", $body(1)), 409, 'OWN_ACCOUNT');
        Browser::error($browser->post("/api/users/{$a}/temporary-password", ['version' => 1]), 409, 'OWN_ACCOUNT');
        Browser::error($browser->post("/api/users/{$a}/unlock"), 409, 'OWN_ACCOUNT');
        // A saját megjelenített nevét módosíthatja.
        Browser::data($browser->send('PUT', "/api/users/{$a}", $body(1, ['roles' => ['admin']])));
    });

    foreach (['inaktiválás' => $deactivate, 'szerepkör elvétele' => static fn (World $w, int $by, int $target): Call => $update($w, $by, $target, ['auditor'])] as $name => $operation) {
        $suite->integration("AC-107 Két admin egyidejű, egymást érintő művelete után marad aktív admin: {$name}", static function (World $w) use ($admins, $operation): void {
            [$a, $b] = $admins($w);
            [$first, $second] = $w->race($operation($w, $a, $b), $operation($w, $b, $a));
            $first->assertSuccess();
            $second->assertRefused(ErrorCode::Unauthenticated);
            Assert::same([$a], $w->column(
                "SELECT u.id FROM users u JOIN user_roles ur ON ur.user_id = u.id JOIN roles r ON r.id = ur.role_id
                 WHERE r.code = 'admin' AND u.status = 'ACTIVE'",
            ));
        });

        $suite->integration("AC-107 Két különböző admin egyidejű kiejtése sem hagyja admin nélkül a rendszert: {$name}", static function (World $w) use ($admins, $operation): void {
            [$a, $b] = $admins($w);
            // A két kérő maga nem admin, ezért csak az utolsó admin szabálya védhet.
            $w->sql("INSERT INTO role_permissions SELECT r.id, p.id FROM roles r, permissions p WHERE r.code = 'auditor' AND p.code = 'user.manage'");
            try {
                $calls = [$operation($w, $w->web()->account('kezelo1', ['auditor']), $a), $operation($w, $w->web()->account('kezelo2', ['auditor']), $b)];
                [$first, $second] = $w->race(...$calls);
            } finally {
                $w->sql("DELETE rp FROM role_permissions rp JOIN roles r ON r.id = rp.role_id JOIN permissions p ON p.id = rp.permission_id
                         WHERE r.code = 'auditor' AND p.code = 'user.manage'");
            }
            $first->assertSuccess();
            $second->assertRefused(ErrorCode::LastAdmin);
        });
    }

    $suite->integration('A kérés közben kilépésre kényszerített admin művelete már nem hajtódik végre', static function (World $w) use ($admins, $deactivate): void {
        [$a, $b] = $admins($w);
        $id = $w->web()->account('anna', ['auditor']);
        $call = $deactivate($w, $b, $id);
        $w->run($deactivate($w, $a, $b));
        Assert::throws(AuthenticationException::class, static fn (): mixed => $w->run($call));
        Assert::same(['ACTIVE'], $w->column('SELECT status FROM users WHERE id = ?', [$id]));
    });

    $suite->integration('AC-108 Össze nem vonható szerepkör és hiányzó tulajdonos elutasítva', static function (World $w) use ($admins, $body): void {
        [, , $b] = $admins($w);
        $owner = $w->owner('T1');
        $id = $w->web()->account('anna', ['auditor']);
        $before = $w->snapshot();
        foreach ([
            [['owner_user', 'auditor'], [$owner], 'USER_ROLES_NOT_ALLOWED'],
            [['owner_user'], [], 'USER_NEEDS_OWNER'],
            [['purchaser'], [], 'USER_NEEDS_OWNER'],
            [['purchaser', 'warehouse_worker'], [], 'USER_NEEDS_OWNER'],
        ] as [$roles, $owners, $code]) {
            Browser::error($b->send('PUT', "/api/users/{$id}", $body(1, ['roles' => $roles, 'owner_ids' => $owners])), 422, $code);
            Browser::error($b->post('/api/users', ['username' => 'uj.nev', 'display_name' => 'Név', 'roles' => $roles, 'owner_ids' => $owners]), 422, $code);
        }
        $w->assertUnchanged($before, 'Az elutasított mentés változást hagyott');
        Browser::data($b->send('PUT', "/api/users/{$id}", $body(1, ['roles' => ['owner_user'], 'owner_ids' => [$owner]])));
    });

    $suite->integration('AC-109 A második admin mentése ütközést jelez, az első módosítása megmarad', static function (World $w) use ($admins, $body): void {
        [, , $first] = $admins($w);
        $second = $w->web()->loggedIn('admin.b');
        $id = $w->web()->account('anna', ['auditor']);
        $version = Browser::data($first->get("/api/users/{$id}"))['version'];
        Assert::same($version, Browser::data($second->get("/api/users/{$id}"))['version']);
        Browser::data($first->send('PUT', "/api/users/{$id}", $body($version, ['display_name' => 'Első'])));
        Browser::error($second->send('PUT', "/api/users/{$id}", $body($version, ['display_name' => 'Második'])), 409, 'CONCURRENT_CHANGE');
        foreach (['deactivate', 'temporary-password'] as $action) {
            Browser::error($second->post("/api/users/{$id}/{$action}", ['version' => $version]), 409, 'CONCURRENT_CHANGE');
        }
        Assert::same(['Első'], $w->column('SELECT display_name FROM users WHERE id = ?', [$id]));
        // A felhasználó belépése nem számít adatlap-módosításnak.
        $w->web()->loggedIn('anna');
        Browser::data($second->send('PUT', "/api/users/{$id}", $body($version + 1, ['display_name' => 'Második'])));
    });

    $suite->integration('AC-109 Egyidejű mentésből pontosan egy érvényesül', static function (World $w) use ($admins, $update): void {
        [$a, $b] = $admins($w);
        $id = $w->web()->account('anna', ['auditor']);
        [$first, $second] = $w->race($update($w, $a, $id, ['warehouse_worker']), $update($w, $b, $id, ['trouble_shooter']));
        $first->assertSuccess();
        $second->assertRefused(ErrorCode::ConcurrentChange);
    });

    $suite->integration('Az ideiglenes jelszó feloldja a zárolást, és minden munkamenetet megszüntet; inaktívnak nem adható', static function (World $w) use ($admins): void {
        [, , $b] = $admins($w);
        $web = $w->web();
        $id = $web->account('anna', ['auditor']);
        $user = $web->loggedIn('anna');
        for ($i = 1; $i <= 5; $i++) {
            $web->browser()->login('anna', 'rossz');
        }
        $temporary = Browser::data($b->post("/api/users/{$id}/temporary-password", ['version' => 1]))['temporary_password'];
        Browser::error($user->get('/api/session'), 401, 'UNAUTHENTICATED');
        Browser::error($web->browser()->login('anna', WebApp::PASSWORD), 401, 'LOGIN_FAILED');
        Browser::data($web->browser()->login('anna', $temporary));
        Browser::data($b->post("/api/users/{$id}/deactivate", ['version' => 2]));
        Browser::error($b->post("/api/users/{$id}/deactivate", ['version' => 3]), 409, 'USER_STATUS_NOT_ALLOWED');
        Browser::error($b->post("/api/users/{$id}/temporary-password", ['version' => 3]), 409, 'USER_STATUS_NOT_ALLOWED');
    });

    $suite->integration('A lejárat pontosan ideiglenes jelszónál kitöltött (adatbázis-megkötés)', static function (World $w): void {
        $id = $w->web()->account('anna', ['auditor']);
        foreach (['password_is_temporary = 1', 'password_expires_at = UTC_TIMESTAMP(3)', 'security_version = 0'] as $change) {
            $e = Assert::throws(PDOException::class, static fn (): null => $w->sql("UPDATE users SET {$change} WHERE id = ?", [$id]));
            Assert::same(3819, $e->errorInfo[1]);
        }
    });

    // ---------------------------------------------------------------- bin/create-admin.php

    /** @return array{int, string} kilépési kód és kimenet */
    $createAdmin = static function (string $root, string ...$arguments): array {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/../../bin/create-admin.php', ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            env_vars: ['GA_APP_LOCAL_CONFIG' => WebApp::configFile($root)] + getenv(),
        );
        $output = stream_get_contents($pipes[1]);

        return [proc_close($process), $output];
    };
    $printed = static function (string $output): string {
        Assert::true(preg_match('/^Ideiglenes jelszó: (\S+)$/m', $output, $match) === 1, $output);

        return $match[1];
    };

    $suite->integration('Az első admin parancssorból jön létre, második csak a felületen', static function (World $w) use ($createAdmin, $printed): void {
        $web = $w->web();
        foreach ([[], ['elso.admin'], ['elso.admin', 'Első Admin', 'jelszo']] as $arguments) {
            [$code, $output] = $createAdmin($web->root, ...$arguments);
            Assert::same(2, $code);
            Assert::contains('Használat:', $output);
        }
        [$code, $output] = $createAdmin($web->root, 'elso.admin', 'Első Admin');
        Assert::same(0, $code, $output);
        $temporary = $printed($output);
        [$code, $output] = $createAdmin($web->root, 'masodik.admin', 'Második');
        Assert::same(2, $code);
        Assert::contains('Már van aktív adminisztrátor', $output);
        Assert::same(1, $w->count('users'));

        $b = $web->browser();
        Assert::true(Browser::data($b->login('elso.admin', $temporary))['password_change_required'], 'Kötelező jelszócsere.');
        Browser::data($b->post('/api/password', ['current_password' => $temporary, 'new_password' => 'sajat hosszu jelmondat']));
        Browser::data($b->get('/api/users'));

        // Új ideiglenes jelszó: a zárolás és a munkamenet is megszűnik.
        for ($i = 1; $i <= 5; $i++) {
            $web->browser()->login('elso.admin', 'rossz');
        }
        [$code, $output] = $createAdmin($web->root, '--reset', 'elso.admin');
        Assert::same(0, $code, $output);
        Browser::error($b->get('/api/users'), 401, 'UNAUTHENTICATED');
        Browser::data($b->login('elso.admin', $printed($output)));

        $web->account('anna', ['auditor']);
        foreach (['anna', 'nincs'] as $name) {
            [$code, $output] = $createAdmin($web->root, '--reset', $name);
            Assert::same(2, $code);
            Assert::contains('Nincs ilyen nevű aktív adminisztrátor', $output);
        }
        $log = json_encode($w->rows('SELECT * FROM audit_log')) . $web->log();
        Assert::notContains($temporary, $log);
    });
};
