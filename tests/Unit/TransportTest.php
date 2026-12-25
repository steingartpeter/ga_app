<?php

declare(strict_types=1);

use App\Interface\Transport\Credentials;
use App\Interface\Transport\Deadline;
use App\Interface\Transport\ListingBuffer;
use App\Interface\Transport\LocalTransport;
use App\Interface\Transport\RemoteFile;
use App\Interface\Transport\RemoteFileException;
use App\Interface\Transport\RemoteListing;
use App\Interface\Transport\RemoteName;
use App\Interface\Transport\SecretStore;
use App\Interface\Transport\TransportException;
use App\Interface\Transport\TransportFactory;
use App\Interface\Transport\TransportSettings;
use Tests\Support\Assert;
use Tests\Support\Suite;

return static function (Suite $suite): void {
    /** Ideiglenes gyökérmappa in és arch almappával, mellette egy kívül eső fájllal. */
    $sandbox = static function (callable $work): void {
        $base = sys_get_temp_dir() . '/ga_app_transport_' . bin2hex(random_bytes(6));
        array_map(mkdir(...), [$base, "{$base}/root", "{$base}/root/in", "{$base}/root/arch", "{$base}/outside"]);
        file_put_contents("{$base}/outside/titkos.csv", 'kívül');
        try {
            $work($base);
        } finally {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($files as $file) {
                $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($base);
        }
    };

    $suite->unit('Távoli fájlnév: útvonal és vezérlőkarakter elutasítva', static function (): void {
        foreach (['', '.', '..', '../a.csv', 'a/b.csv', '/etc/passwd', 'a\\b.csv', "a\0.csv", "a\r\nDELE b.csv", "a\u{202E}.csv", "\xFF.csv", str_repeat('a', 256)] as $name) {
            Assert::true(!RemoteName::isSafe($name), 'Elfogadott név: ' . json_encode($name, JSON_INVALID_UTF8_SUBSTITUTE));
        }
        foreach (['a.csv', 'Kolli lista (1) "új" ékezettel.csv', '..a.csv'] as $name) {
            Assert::true(RemoteName::isSafe($name), "Elutasított név: {$name}");
        }
    });

    $suite->unit('Helyi átvitel: a gyökérmappából kivezető csatornamappa nem használható', static function () use ($sandbox): void {
        $sandbox(static function (string $base): void {
            symlink("{$base}/outside", "{$base}/root/link");
            mkdir("{$base}/root2");
            foreach (['../outside', 'in/../../outside', 'link', '../root2', 'nincs', "in\0"] as $directory) {
                Assert::throws(TransportException::class, static fn () => (new LocalTransport("{$base}/root", $directory, null))->list());
            }
            Assert::throws(TransportException::class, static fn () => (new LocalTransport('', 'in', null))->list());
        });
    });

    $suite->unit('Helyi átvitel: hivatkozás, almappa és kivezető név nem olvasható', static function () use ($sandbox): void {
        $sandbox(static function (string $base): void {
            symlink("{$base}/outside/titkos.csv", "{$base}/root/in/link.csv");
            mkdir("{$base}/root/in/mappa.csv");
            $transport = new LocalTransport("{$base}/root", 'in', 'arch');
            foreach (['link.csv', 'mappa.csv', '../../outside/titkos.csv', 'nincs.csv'] as $name) {
                Assert::throws(RemoteFileException::class, static fn () => $transport->stat($name));
                Assert::throws(RemoteFileException::class, static fn () => $transport->download($name, "{$base}/cel", 100));
                Assert::throws(RemoteFileException::class, static fn () => $transport->delete($name));
                Assert::throws(RemoteFileException::class, static fn () => $transport->archive($name, 'x.csv'));
            }
            Assert::true(!file_exists("{$base}/cel"), 'Félkész helyi fájl maradt.');
            Assert::same('kívül', file_get_contents("{$base}/outside/titkos.csv"));
        });
    });

    $suite->unit('Helyi átvitel: letöltés, méretkorlát, archiválás felülírás nélkül', static function () use ($sandbox): void {
        $sandbox(static function (string $base): void {
            file_put_contents("{$base}/root/in/a.csv", '12345');
            $transport = new LocalTransport("{$base}/root", 'in', 'arch');
            Assert::same(5, $transport->stat('a.csv')->sizeBytes);
            Assert::throws(RemoteFileException::class, static fn () => $transport->download('a.csv', "{$base}/cel", 4));
            Assert::true(!file_exists("{$base}/cel"), 'Félkész helyi fájl maradt.');
            $transport->download('a.csv', "{$base}/cel", 5);
            Assert::same('12345', file_get_contents("{$base}/cel"));
            file_put_contents("{$base}/root/arch/b.csv", 'régi');
            Assert::throws(RemoteFileException::class, static fn () => $transport->archive('a.csv', 'b.csv'));
            Assert::same('régi', file_get_contents("{$base}/root/arch/b.csv"));
            $transport->archive('a.csv', 'c.csv');
            Assert::same([], $transport->list()->names);
        });
    });

    $suite->unit('SFTP és FTPS: ellenőrzés vagy titok nélkül kapcsolat sem indul, és a titok nem szivárog', static function (): void {
        $secret = 'nagyon-titkos';
        $store = new SecretStore(['jelszo' => ['password' => $secret], 'ures' => []]);
        $factory = new TransportFactory($store, '');
        $settings = static fn (string $type, string $key, ?string $fingerprint = null, string $directory = '/in', string $host = '127.0.0.1')
            => new TransportSettings($type, $directory, null, $host, 1, 'user', $key, $fingerprint);
        $valid = 'SHA256:' . str_repeat('A', 43);
        $expected = [
            'kiszolgálókulcsa' => [
                $settings('SFTP', 'jelszo'),
                $settings('SFTP', 'jelszo', 'MD5:' . str_repeat('0', 43)),
                $settings('SFTP', 'jelszo', 'SHA256:rovid'),
            ],
            'hiányzik a config' => [$settings('SFTP', 'nincs', $valid)],
            'jelsz' => [$settings('SFTP', 'ures', $valid), $settings('FTPS', 'ures')],
            'mappája' => [$settings('SFTP', 'jelszo', $valid, '/in/../x'), $settings('FTPS', 'jelszo', null, "/in\r\nDELE x")],
            'kiszolgálójának neve' => [$settings('FTPS', 'jelszo', null, '/in', 'a@b'), $settings('SFTP', 'jelszo', $valid, '/in', 'a/b')],
        ];
        foreach ($expected as $text => $cases) {
            foreach ($cases as $case) {
                $e = Assert::throws(TransportException::class, static fn () => $factory->create($case, Deadline::after(10))->list());
                Assert::contains($text, $e->getMessage());
            }
        }
        // Az 1-es porton semmi nem figyel: valódi kapcsolódási hiba, hálózat nélkül.
        $e = Assert::throws(TransportException::class, static fn () => $factory->create($settings('SFTP', 'jelszo', $valid), Deadline::after(10))->list());
        foreach ([(string) $e, print_r($store, true), print_r(new Credentials($secret), true)] as $output) {
            Assert::notContains($secret, $output);
        }
    });

    $suite->unit('Távoli lista: 1 MB-nál megszakad, a félbevágott utolsó név kimarad', static function (): void {
        $buffer = new ListingBuffer();
        $chunk = str_repeat(str_repeat('a', 98) . "\r\n", 100);
        for ($i = 0; $i < 104; $i++) {
            Assert::same(strlen($chunk), $buffer->append($chunk));
        }
        Assert::same([10400, true], [count($buffer->listing()->names), $buffer->listing()->isComplete]);
        Assert::same(0, $buffer->append($chunk));
        $listing = $buffer->listing();
        Assert::same([10485, false], [count($listing->names), $listing->isComplete]);
        Assert::same([98], array_values(array_unique(array_map(strlen(...), $listing->names))));

        $single = new ListingBuffer();
        $single->append(str_repeat('a', RemoteListing::MAX_BYTES + 1));
        Assert::same([], $single->listing()->names);
    });

    $suite->unit('Távoli fájl: hiányos vagy tárolhatatlan adattal soha nem számít változatlannak', static function (): void {
        foreach ([[null, null], [5, null], [null, 5], [5, -1], [5, 253402300800]] as [$size, $time]) {
            $file = new RemoteFile('a.csv', $size, $time);
            Assert::true(!$file->isUnchanged($file), json_encode([$size, $time]) . ' változatlannak számított');
        }
        $file = new RemoteFile('a.csv', 5, 100);
        Assert::true($file->isUnchanged(new RemoteFile('a.csv', 5, 100)), 'A változatlan fájl megváltozottnak számított.');
        Assert::true(!$file->isUnchanged(new RemoteFile('a.csv', 5, 101)), 'A megváltozott fájl változatlannak számított.');
    });

    $suite->unit('Időkeret: a művelet korlátja a hátralévő idő, de soha nem korlátlan', static function (): void {
        Assert::same([true, 1], [Deadline::after(0)->isExpired(), Deadline::after(0)->secondsAtMost(300)]);
        Assert::same([false, 300], [Deadline::after(1000)->isExpired(), Deadline::after(1000)->secondsAtMost(300)]);
        Assert::true(Deadline::after(10)->secondsAtMost(300) <= 10, 'A korlát túllépi az időkeretet.');
    });
};
