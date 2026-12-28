<?php

declare(strict_types=1);

use App\Core\ProcessLock;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\ForbiddenException;
use App\Domain\Stock\StockStatus;
use App\Interface\Outbox\OutboxReport;
use App\Interface\Outbox\OutboxRepository;
use Tests\Support\Assert;
use Tests\Support\InjectedFault;
use Tests\Support\Suite;
use Tests\Support\World;

/* Visszajelzés és küldés (spec-02, 3.9 és 4.3) helyi csatornán. Minden adat kitalált. */
return static function (Suite $suite): void {
    /** Lezárt avizó egy átvett tétellel. @return array<string, mixed> az outbox sora */
    $closed = static function (World $w, ?int $ownerId = null, string $number = 'P-1'): array {
        $ownerId ??= $w->owner('T1');
        isset($w->locations["N-{$ownerId}"]) || $w->location("N-{$ownerId}", 'NEW_PART');
        $item = $w->column('SELECT id FROM items WHERE owner_id = ? AND item_number = ?', [$ownerId, $number])[0] ?? $w->item($ownerId, $number);
        $w->receive($ownerId, $item, "N-{$ownerId}", 5);

        return $w->rows('SELECT * FROM outbox_messages ORDER BY id DESC LIMIT 1')[0];
    };
    $message = static fn (World $w, int $id): array => $w->rows('SELECT * FROM outbox_messages WHERE id = ?', [$id])[0];
    $counts = static fn (OutboxReport $r): array => [$r->sent, $r->postponed, $r->failed, $r->problems];
    $due = static fn (World $w): null => $w->sql('UPDATE outbox_messages SET next_attempt_at = UTC_TIMESTAMP(3)');

    $suite->integration('Visszajelzés: tartalom, fejléc, sérült áru, képletnek látszó szöveg és állandó fájlnév', static function (World $w): void {
        $owner = $w->owner('T1');
        $w->location('N', 'NEW_PART');
        $w->location('Z', 'BLOCKED');
        $id = $w->package($owner, [[$w->item($owner, '=1+1'), 12], [$w->item($owner, 'P;"2'), 3]]);
        $w->do('warehouse_worker', 'receive', $id, '=1+1', 'N', 12);
        $w->do('warehouse_worker', 'receive', $id, '=1+1', 'Z', 1, StockStatus::Damaged, true);
        $notice = $w->noticeOf($id);
        $w->finishShipment($w->shipmentOf($id));
        $w->do('warehouse_manager', 'closeDiscrepancy', $notice, 'Rendben');
        [$row] = $w->rows('SELECT * FROM outbox_messages');
        [$closedAt] = $w->column("SELECT DATE_FORMAT(closed_at, '%Y-%m-%dT%H:%i:%sZ') FROM inbound_notices");
        Assert::same(
            "szamla;csomag;cikkszam;vart;atvett;serult;visszatartott;lezarva_utc\r\n"
            . "SZLA-1;K-1;'=1+1;12;13;1;0;{$closedAt}\r\n"
            . "SZLA-1;K-1;\"P;\"\"2\";3;0;0;0;{$closedAt}\r\n",
            $row['content'],
        );
        Assert::same(sprintf('receipt-%010d-%s.csv', $notice, strtr($closedAt, ['-' => '', ':' => ''])), $row['file_name']);
    });

    $suite->integration('Küldés: a végleges néven teljes fájl jelenik meg, ideiglenes fájl nem marad, kétszer nem megy', static function (World $w) use ($closed, $message, $counts): void {
        $channel = $w->inbox()->outboundChannel('ki', $owner = $w->owner('T1'));
        $row = $closed($w, $owner);
        Assert::same($channel, $row['channel_id']);
        Assert::same([1, 0, 0, 0], $counts($w->inbox()->outbox()->sender->run()));
        Assert::same($row['content'], file_get_contents($w->inbox()->remote($row['file_name'], 'ki')));
        Assert::same([$row['file_name']], array_values(array_diff(scandir(dirname($w->inbox()->remote('x', 'ki'))), ['.', '..'])));
        $sent = $message($w, $row['id']);
        Assert::same(['SENT', 1, true, null], [$sent['status'], $sent['attempt_count'], $sent['sent_at'] !== null, $sent['last_error']]);
        Assert::same([0, 0, 0, 0], $counts($w->inbox()->outbox()->sender->run()));
    });

    $suite->integration('AC-75 Elérhetetlen csatorna: növekvő várakozás, a korlát után FAILED, az avizó CLOSED marad; kézi újraindítás', static function (World $w) use ($closed, $message, $counts, $due): void {
        $w->inbox()->outboundChannel('ki', $owner = $w->owner('T1'));
        $row = $closed($w, $owner);
        $w->inbox()->settings = ['outbox_max_attempts' => 4, 'outbox_retry_seconds' => 100, 'outbox_max_retry_seconds' => 300];
        $folder = dirname($w->inbox()->remote('x', 'ki'));
        rmdir($folder);
        $service = $w->inbox()->outbox();
        foreach ([100, 200, 300] as $index => $wait) {
            Assert::same([0, 1, 0, 0], $counts($service->sender->run()));
            [$left] = $w->column('SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(3), next_attempt_at) FROM outbox_messages');
            Assert::true($left > $wait - 10 && $left <= $wait, "A(z) {$index}. várakozás {$left} mp");
            Assert::same([0, 0, 0, 0], $counts($service->sender->run()), 'A nem esedékes sor nem megy');
            $due($w);
        }
        Assert::same([0, 0, 1, 0], $counts($service->sender->run()));
        $failed = $message($w, $row['id']);
        Assert::same(['FAILED', 4, 'CLOSED'], [$failed['status'], $failed['attempt_count'], $w->noticeStatus($row['reference_id'])]);
        $problems = $service->messages->problems($w->actor('admin'));
        Assert::same([['FAILED', $failed['last_error']]], array_map(static fn (array $p): array => [$p['problem'], $p['last_error']], $problems));
        Assert::true(!array_key_exists('content', $problems[0]), 'A lista tartalmat ad vissza.');
        Assert::notContains($w->inbox()->root, $failed['last_error'], 'Helyi útvonal a hibaüzenetben');

        mkdir($folder);
        $service->messages->restart($w->actor('admin'), $row['id']);
        Assert::same(['PENDING', 0], [$message($w, $row['id'])['status'], $message($w, $row['id'])['attempt_count']]);
        Assert::same(1, $w->count('audit_log', "action = 'outbox_message.restart'"));
        Assert::same([1, 0, 0, 0], $counts($service->sender->run()));
        Assert::true(file_exists($w->inbox()->remote($row['file_name'], 'ki')), 'Az újraindított küldés más néven ment.');
    });

    $suite->integration('Kézi újraindítás és hibalista: jogosultság, csak FAILED sor, ismeretlen azonosító', static function (World $w) use ($closed): void {
        $id = $closed($w)['id'];
        $service = $w->inbox()->outbox()->messages;
        foreach (['warehouse_worker', 'trouble_shooter', 'warehouse_manager', 'auditor', 'purchasing_manager', 'owner_user'] as $role) {
            Assert::throws(ForbiddenException::class, static fn () => $service->restart($w->actor($role), $id));
        }
        Assert::throws(ForbiddenException::class, static fn () => $service->problems($w->actor('owner_user')));
        $before = $w->snapshot();
        $admin = $w->actor('admin');
        $before['users'] = $w->snapshot()['users'];
        Assert::fails(ErrorCode::MessageStatusNotAllowed, static fn () => $service->restart($admin, $id));
        Assert::fails(ErrorCode::MessageNotFound, static fn () => $service->restart($admin, 999_999_999));
        $w->assertUnchanged($before, 'Az elutasított újraindítás változást hagyott');
    });

    $suite->integration('Csatorna nélküli sor várakozik és látható; a később beállított csatornán elmegy', static function (World $w) use ($closed, $counts): void {
        $w->inbox();
        $row = $closed($w);
        $service = $w->inbox()->outbox();
        Assert::same([null, [0, 0, 0, 0]], [$row['channel_id'], $counts($service->sender->run())]);
        Assert::same(['NO_CHANNEL'], array_column($service->messages->problems($w->actor('auditor')), 'problem'));
        $w->inbox()->outboundChannel('masik', $w->owner('T2'));
        Assert::same([0, 0, 0, 0], $counts($service->sender->run()), 'Más tulajdonos csatornáján nem mehet');
        $w->inbox()->outboundChannel('ki', $w->ownerId('T1'));
        Assert::same([1, 0, 0, 0], $counts($service->sender->run()));
        Assert::true(file_exists($w->inbox()->remote($row['file_name'], 'ki')), 'A fájl nem érkezett meg.');
    });

    $suite->integration('Inaktív csatorna sora próbálkozás nélkül vár', static function (World $w) use ($closed, $message, $counts): void {
        $w->inbox()->outboundChannel('ki', $owner = $w->owner('T1'));
        $row = $closed($w, $owner);
        $w->sql('UPDATE interface_channels SET is_active = 0');
        $service = $w->inbox()->outbox();
        Assert::same([0, 0, 0, 0], $counts($service->sender->run()));
        Assert::same(0, $message($w, $row['id'])['attempt_count']);
        Assert::same(['CHANNEL_INACTIVE'], array_column($service->messages->problems($w->actor('admin')), 'problem'));
    });

    $suite->integration('Inaktivált csatorna várakozó és újraindított sora az aktív csatornán megy el; aktív csatornájú és SENDING sor nem vándorol', static function (World $w) use ($closed, $message, $counts): void {
        $old = $w->inbox()->outboundChannel('regi', $owner = $w->owner('T1'));
        [$pending, $failed, $sending] = [$closed($w, $owner), $closed($w, $owner), $closed($w, $owner)];
        $w->sql("UPDATE outbox_messages SET status = 'FAILED', attempt_count = 10, last_error = 'Próba' WHERE id = ?", [$failed['id']]);
        $w->sql("UPDATE outbox_messages SET status = 'SENDING', attempt_count = 1 WHERE id = ?", [$sending['id']]);
        $w->sql('UPDATE interface_channels SET is_active = 0');
        $new = $w->inbox()->outboundChannel('uj', $owner);
        $w->inbox()->outbox()->messages->restart($w->actor('admin'), $failed['id']);
        $repository = new OutboxRepository($w->environment->app);
        $repository->assignChannels();
        $channels = static fn (): array => array_map(
            static fn (array $row): int => $message($w, $row['id'])['channel_id'],
            [$pending, $failed, $sending],
        );
        Assert::same([$new, $new, $old], $channels());
        $w->sql('UPDATE interface_channels SET is_active = 1');
        $repository->assignChannels();
        Assert::same([$new, $new, $old], $channels(), 'Az aktív csatornájú sor akkor sem vándorol, ha van kisebb azonosítójú');
        Assert::same([2, 1, 0, 0], $counts($w->inbox()->outbox()->sender->run()));
        foreach ([$pending, $failed] as $row) {
            Assert::true(file_exists($w->inbox()->remote($row['file_name'], 'uj')), 'A fájl nem az új csatornán ment.');
        }
    });

    $suite->integration('Kevés hátralévő idővel új küldés nem indul, és a kimaradó sor nem veszít próbálkozást', static function (World $w) use ($closed, $message, $counts): void {
        $w->inbox()->outboundChannel('ki', $owner = $w->owner('T1'));
        [$first, $second] = [$closed($w, $owner), $closed($w, $owner)];
        $w->inbox()->settings = ['max_seconds_per_channel' => 4];
        $w->environment->hook->after = static function (string $sql): void {
            str_contains($sql, 'sent_at = UTC_TIMESTAMP') && usleep(2_100_000);
        };
        Assert::same([1, 0, 0, 0], $counts($w->inbox()->outbox()->sender->run()));
        $w->environment->hook->after = null;
        Assert::same(['SENT', 'PENDING', 0], [
            $message($w, $first['id'])['status'], $message($w, $second['id'])['status'], $message($w, $second['id'])['attempt_count'],
        ]);
        Assert::contains('futásonkénti korlát', $w->inbox()->log());
    });

    $suite->integration('A feltöltés után, a nyugtázás előtt megszakadt küldés ugyanazon a néven megismétlődik', static function (World $w) use ($closed, $message, $counts, $due): void {
        $w->inbox()->outboundChannel('ki', $owner = $w->owner('T1'));
        $row = $closed($w, $owner);
        $sender = $w->inbox()->outbox()->sender;
        $w->environment->hook->after = static function (string $sql): void {
            if (str_contains($sql, 'sent_at = UTC_TIMESTAMP')) {
                throw new InjectedFault('A folyamat megszakadt.');
            }
        };
        Assert::same([0, 0, 0, 1], $counts($sender->run()));
        $w->environment->hook->after = null;
        $path = $w->inbox()->remote($row['file_name'], 'ki');
        Assert::same(['SENDING', $row['content']], [$message($w, $row['id'])['status'], file_get_contents($path)]);
        Assert::same([0, 1, 0, 0], $counts($sender->run()), 'A megszakadt küldés várakozásba kerül');
        $due($w);
        file_put_contents($path, 'csonka');
        file_put_contents("{$path}.part", 'félkész');
        Assert::same([1, 0, 0, 0], $counts($sender->run()));
        Assert::same([$row['content'], false], [file_get_contents($path), file_exists("{$path}.part")]);
    });

    $suite->integration('Egy fájl hibája a többit nem, a csatorna hibája a csatorna többi sorát próbálkozás nélkül tartja vissza', static function (World $w) use ($closed, $message, $counts, $due): void {
        [$t1, $t2] = [$w->owner('T1'), $w->owner('T2')];
        $w->inbox()->outboundChannel('egy', $t1);
        $w->inbox()->outboundChannel('ketto', $t2);
        [$a, $b, $c] = [$closed($w, $t1), $closed($w, $t1), $closed($w, $t2)];
        mkdir($w->inbox()->remote($a['file_name'], 'egy'));
        $sender = $w->inbox()->outbox()->sender;
        Assert::same([2, 1, 0, 0], $counts($sender->run()));
        Assert::same(['PENDING', 'SENT', 'SENT'], $w->column('SELECT status FROM outbox_messages ORDER BY id'));

        $d = $closed($w, $t1);
        $due($w);
        rmdir($w->inbox()->remote($a['file_name'], 'egy'));
        rename(dirname($w->inbox()->remote('x', 'egy')), $w->inbox()->root . '/remote/elvitt');
        Assert::same([0, 1, 0, 0], $counts($sender->run()));
        Assert::same(2, $message($w, $a['id'])['attempt_count'] + $message($w, $d['id'])['attempt_count']);
    });

    $suite->integration('Futásonkénti fájlkorlát: a maradék a következő futásban megy', static function (World $w) use ($closed, $counts): void {
        $w->inbox()->outboundChannel('ki', $owner = $w->owner('T1'));
        for ($i = 0; $i < 3; $i++) {
            $closed($w, $owner);
        }
        $w->inbox()->settings = ['max_files_per_channel' => 2];
        $sender = $w->inbox()->outbox()->sender;
        Assert::same([2, 0, 0, 0], $counts($sender->run()));
        Assert::contains('futásonkénti korlát', $w->inbox()->log());
        Assert::same([1, 0, 0, 0], $counts($sender->run()));
    });

    $suite->integration('Feltöltés közben nincs nyitott tranzakció', static function (World $w) use ($closed): void {
        $w->inbox()->outboundChannel('ki', $owner = $w->owner('T1'));
        $row = $closed($w, $owner);
        $states = [];
        $w->environment->hook->after = static function (string $sql) use ($w, &$states, $row): void {
            // A sor lekérése a feltöltés előtti utolsó, a nyugtázó zárolás a feltöltés utáni első utasítás.
            if (str_contains($sql, 'FOR UPDATE') && str_contains($sql, 'outbox_messages')) {
                $states[] = [
                    file_exists($w->inbox()->remote($row['file_name'], 'ki')),
                    $w->column('SELECT status FROM outbox_messages WHERE id = ?', [$row['id']])[0],
                ];
            }
        };
        $w->inbox()->outbox()->sender->run();
        // Másik kapcsolatból nézve a feltöltés befejezésekor a SENDING állapot már véglegesített.
        Assert::same([[false, 'PENDING'], [false, 'PENDING'], [true, 'SENDING']], $states);
    });

    $suite->integration('bin/send-outbox.php: küldés, kilépési kódok, párhuzamos futás kizárása', static function (World $w) use ($closed, $message): void {
        $w->inbox()->outboundChannel('ki', $owner = $w->owner('T1'));
        $row = $closed($w, $owner);
        $run = static fn (string ...$arguments): array => $w->inbox()->script('send-outbox.php', [], ...$arguments);
        Assert::same(2, $run('felesleges')[0]);
        $lock = new ProcessLock($w->environment->control);
        Assert::true($lock->acquire('outbox-send'), 'A zár nem szerezhető meg.');
        try {
            Assert::same(3, $run()[0]);
            Assert::same('PENDING', $message($w, $row['id'])['status']);
        } finally {
            $w->environment->control->exec('DO RELEASE_ALL_LOCKS()');
        }
        [$code, $output] = $run();
        Assert::same(0, $code, $output);
        Assert::contains('Elküldve: 1', $output);
        $closed($w, $owner);
        rename(dirname($w->inbox()->remote('x', 'ki')), $w->inbox()->root . '/remote/elvitt');
        Assert::same(1, $run()[0]);
    });
};
