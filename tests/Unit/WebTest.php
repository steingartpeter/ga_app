<?php

declare(strict_types=1);

use App\Core\Access;
use App\Core\HttpError;
use App\Core\IpAddress;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\ValidationException;
use App\Domain\User\AccountWriter;
use App\Domain\User\BcryptHasher;
use App\Domain\User\PasswordPolicy;
use App\Domain\User\Username;
use App\Domain\User\UserServices;
use Tests\Support\Assert;
use Tests\Support\Suite;

/** A webes alapréteg és a jelszókezelés adatbázis nélküli részei. */
return static function (Suite $suite): void {
    $handler = static fn (): Response => Response::data(null);
    $list = __DIR__ . '/../../src/Domain/User/common_passwords.txt';

    $suite->unit('AC-111 Hozzáférési szabály nélküli és kétszer megadott útvonal nem vehető fel', static function () use ($handler): void {
        $router = new Router();
        Assert::throws(LogicException::class, static fn (): null => $router->add('GET', '/uj', null, $handler));
        Assert::same([], $router->routes());
        $router->add('GET', '/uj', Access::public(), $handler);
        Assert::throws(LogicException::class, static fn (): null => $router->add('GET', '/uj', Access::public(), $handler));
    });

    $suite->unit('Az útvonal azonosítója csak pozitív egész, a cím egésze illeszkedik', static function () use ($handler): void {
        $router = new Router();
        $router->add('GET', '/users/{id}', Access::public(), $handler);
        Assert::same(['id' => 12], $router->match('HEAD', '/users/12')[1]);
        foreach (['/users/0', '/users/-1', '/users/1x', '/users/1/', '/users/1%0A', "/users/1\n", '/users/9999999999999999999', '/Users/1'] as $path) {
            Assert::same(404, Assert::throws(HttpError::class, static fn (): array => $router->match('GET', $path))->status, $path);
        }
        Assert::same(405, Assert::throws(HttpError::class, static fn (): array => $router->match('POST', '/users/1'))->status);
    });

    $suite->unit('A kliens címe: továbbított fejléc csak megbízható proxytól', static function (): void {
        $address = static fn (string $remote, string $forwarded, array $trusted): string => new Request(
            'GET', '/', headers: ['X-Forwarded-For' => $forwarded], remoteAddress: $remote,
        )->clientAddress($trusted);
        $proxy = ['192.0.2.1', '192.0.2.2'];
        Assert::same('192.0.2.9', $address('192.0.2.9', '203.0.113.5', $proxy));
        Assert::same('203.0.113.5', $address('192.0.2.1', '198.51.100.7, 203.0.113.5', $proxy));
        Assert::same('203.0.113.5', $address('192.0.2.1', '203.0.113.5, 192.0.2.2', $proxy));
        Assert::same('192.0.2.1', $address('192.0.2.1', 'hamis', $proxy));
        Assert::same('192.0.2.1', $address('192.0.2.1', '', $proxy));
        Assert::same('192.0.2.9', $address('::ffff:192.0.2.9', '', []));
        Assert::same('2001:db8::1', $address('2001:0DB8:0::0001', '', []));
    });

    $suite->unit('A számlálás egysége IPv4-nél a cím, IPv6-nál az első 64 bit', static function (): void {
        foreach ([
            '192.0.2.9' => '192.0.2.9', '::ffff:192.0.2.9' => '192.0.2.9', '::FFFF:c000:209' => '192.0.2.9',
            '2001:db8:1:2:3:4:5:6' => '2001:db8:1:2::/64', '2001:DB8:1:2::' => '2001:db8:1:2::/64', '::1' => '::/64',
            'fe80::1%eth0' => 'fe80::/64', 'hamis' => '', '' => '',
        ] as $address => $network) {
            Assert::same($network, IpAddress::network($address), $address);
        }
    });

    $suite->unit('Üres adatbázis-jelszóval a felhasználói modul nem indul', static function (): void {
        // Kapcsolódás nélküli PDO: a hibának az első lekérdezés előtt kell megtörténnie.
        $pdo = (new ReflectionClass(PDO::class))->newInstanceWithoutConstructor();
        $config = ['security' => ['password_cost' => 4], 'database' => ['app' => ['password' => '']]];
        $e = Assert::throws(RuntimeException::class, static fn (): UserServices => UserServices::create($pdo, $config));
        Assert::contains('database.app.password', $e->getMessage());
    });

    $suite->unit('A felhasználónév egységes alakú, összetéveszthető írásmód nem fogadható el', static function (): void {
        Assert::same('anna.kis-2_x', Username::from("  Anna.KIS-2_x\t"));
        foreach (['ab', '.anna', 'anna kis', 'ánna', 'ａｎｎａ', str_repeat('a', 65), "an\0na", "\xff\xff\xff"] as $name) {
            Assert::throws(ValidationException::class, static fn (): string => Username::from($name));
        }
    });

    $suite->unit('AC-91 Ismeretlen fióknál valódi, azonos költségű ellenőrzés fut', static function (): void {
        // A hamis lenyomat akkor ér valamit, ha a bcrypt végigszámolja; szabálytalan lenyomatnál azonnal visszatérne.
        $hasher = new BcryptHasher(10);
        $hash = $hasher->hash('valami hosszu jelszo');
        $time = static function (?string $hash) use ($hasher): int {
            $best = PHP_INT_MAX;
            for ($i = 0; $i < 5; $i++) {
                $started = hrtime(true);
                Assert::same(false, $hasher->verify('rossz', $hash));
                $best = min($best, hrtime(true) - $started);
            }

            return $best;
        };
        $ratio = $time(null) / $time($hash);
        Assert::true($ratio > 0.5 && $ratio < 2, "Eltérő ellenőrzési idő: {$ratio}");
        Assert::true($hasher->verify('valami hosszu jelszo', $hash), 'A helyes jelszó hibásnak számít.');
        Assert::true(!$hasher->verify("valami hosszu jelszo\0x", $hash), 'A nulla bájt utáni rész nem maradhat figyelmen kívül.');
    });

    $suite->unit('Éles beállításnál a jelszóköltség legalább 12', static function (): void {
        // A helyi beállítás felülírása nélküli alapérték.
        Assert::contains("'password_cost' => 12,", file_get_contents(__DIR__ . '/../../config/config.php'));
        Assert::same(12, password_get_info(new BcryptHasher(12)->hash('valami hosszu jelszo'))['options']['cost']);
    });

    $suite->unit('AC-103 A gyakori jelszavak listájának minden eleme hatásos', static function () use ($list): void {
        $entries = array_filter(file($list, FILE_IGNORE_NEW_LINES), static fn (string $line): bool => !str_starts_with($line, '#'));
        Assert::true(count($entries) >= 300, 'Túl rövid lista.');
        $policy = new PasswordPolicy($list);
        foreach ([...array_slice($entries, 0, 5), 'Jelszó123456', 'JELSZO123456', 'PasswordPassword'] as $entry) {
            Assert::contains('túl gyakori', Assert::fails(
                ErrorCode::PasswordNotAllowed,
                static fn (): null => $policy->assertAllowed($entry, 'anna', 'x'),
            )->getMessage());
        }
        foreach ($entries as $entry) {
            Assert::true(mb_strlen($entry) >= 12 && strlen($entry) <= 72 && trim($entry) === $entry, "Hatástalan elem: {$entry}");
        }
        $policy->assertAllowed('ez egy hosszu sajat jelmondat', 'anna', 'x');
    });

    $suite->unit('Az ideiglenes jelszó véletlen, olvasható, és megfelel a hosszkorlátnak', static function (): void {
        $passwords = array_map(static fn (): string => AccountWriter::newPassword(), range(1, 200));
        Assert::same(200, count(array_unique($passwords)));
        foreach ($passwords as $password) {
            Assert::true(preg_match('/\A[2-9a-hjkmnp-z]{4}(-[2-9a-hjkmnp-z]{4}){3}\z/', $password) === 1, $password);
        }
    });

    $suite->unit('AC-113 Az e() minden HTML-jelet szöveggé alakít', static function (): void {
        require_once __DIR__ . '/../../src/Core/functions.php';
        Assert::same('&lt;a href=&quot;x&quot; b=&apos;y&apos;&gt;&amp;amp;', e('<a href="x" b=\'y\'>&amp;'));
        Assert::same(['', '5'], [e(null), e(5)]);
        Assert::true(e("\xff<") !== '' && !str_contains(e("\xff<"), '<'), 'Hibás kódolásnál sem maradhat nyers jel.');
    });
};
