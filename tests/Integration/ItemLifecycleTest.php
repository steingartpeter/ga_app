<?php

declare(strict_types=1);

use App\Domain\Item\ItemStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Stock\StockStatus;
use Tests\Support\Assert;
use Tests\Support\Suite;
use Tests\Support\World;

return static function (Suite $suite): void {
    $suite->integration('AC-01 Két tulajdonos azonos cikkszáma létrejön, ugyanannál a tulajdonosnál hiba', static function (World $w): void {
        [$t1, $t2] = [$w->owner('T1'), $w->owner('T2')];
        $w->do('admin', 'create', $t1, 'P-1', 'Szűrő');
        $w->do('admin', 'create', $t2, 'P-1', 'Szűrő');
        $w->refused(ErrorCode::ItemNumberExists, $w->call('admin', 'create', $t1, 'P-1', 'Másik'));
        Assert::same(2, $w->count('items'));
    });

    $suite->integration('AC-01 A cikkszám ékezetes betűje is nagybetűsen tárolódik', static function (World $w): void {
        $item = $w->do('admin', 'create', $w->owner('T1'), ' szűrő-őű1a ', 'Szűrő');
        Assert::same(['SZŰRŐ-ŐŰ1A', 'SZŰRŐ-ŐŰ1A'], [$item->itemNumber, $w->column('SELECT item_number FROM items')[0]]);
        Assert::same('ACTIVE', $w->column('SELECT status FROM items')[0]);
        Assert::same(1, $w->count('audit_log', "action = 'item.create'"));
    });

    foreach (['kisbetűs' => 'szűrő-1', 'vegyes' => 'SzŰrŐ-1', 'elemi ékezetű' => "szu\u{030B}ro\u{030B}-1", 'szóközös' => " SZŰRŐ-1\t "] as $case => $number) {
        $suite->integration("AC-01 Duplikáció eltérő írásmóddal is hiba: {$case}", static function (World $w) use ($number): void {
            $owner = $w->owner('T1');
            $w->do('admin', 'create', $owner, 'SZŰRŐ-1', 'Szűrő');
            $w->refused(ErrorCode::ItemNumberExists, $w->call('admin', 'create', $owner, $number, 'Szűrő'));
        });
    }

    $suite->integration('AC-01 Ékezetben eltérő cikkszám külön cikk', static function (World $w): void {
        $owner = $w->owner('T1');
        $w->do('admin', 'create', $owner, 'SZURO-1', 'Szűrő');
        $w->do('admin', 'create', $owner, 'SZŰRŐ-1', 'Szűrő');
        Assert::same(2, $w->count('items'));
    });

    $suite->integration('AC-01 Az adatbázisban kisbetűs cikkszám is duplikációnak számít', static function (World $w): void {
        $owner = $w->owner('T1');
        $w->item($owner, 'szűrő-1');
        $w->refused(ErrorCode::ItemNumberExists, $w->call('admin', 'create', $owner, 'SZŰRŐ-1', 'Szűrő'));
    });

    $suite->integration('A vonalkód tulajdonosonként egyedi, két tulajdonosnál azonos lehet', static function (World $w): void {
        [$t1, $t2] = [$w->owner('T1'), $w->owner('T2')];
        $w->do('admin', 'create', $t1, 'P-1', 'Szűrő', '5990001');
        $w->do('admin', 'create', $t2, 'P-1', 'Szűrő', '5990001');
        $w->refused(ErrorCode::ItemBarcodeExists, $w->call('admin', 'create', $t1, 'P-2', 'Szűrő', '5990001'));
    });

    $suite->integration('Inaktív tulajdonoshoz cikk nem vehető fel', static function (World $w): void {
        $owner = $w->owner('T1');
        $w->sql("UPDATE owners SET status = 'INACTIVE' WHERE id = ?", [$owner]);
        $w->refused(ErrorCode::OwnerInactive, $w->call('admin', 'create', $owner, 'P-1', 'Szűrő'));
    });

    $suite->integration('Tiltott állapotátmenetek elutasítva, a megengedettek naplózva', static function (World $w): void {
        $item = $w->item($w->owner('T1'), 'P-1');
        $to = static fn (ItemStatus $s) => $w->call('admin', 'changeStatus', $item, $s);
        $w->refused(ErrorCode::ItemStatusChangeNotAllowed, $to(ItemStatus::Discontinued));
        $w->refused(ErrorCode::ItemStatusChangeNotAllowed, $to(ItemStatus::Active));
        $w->run($to(ItemStatus::PhasingOut));
        $w->run($to(ItemStatus::Discontinued));
        $w->refused(ErrorCode::ItemStatusChangeNotAllowed, $to(ItemStatus::PhasingOut));
        $w->run($to(ItemStatus::Active));
        Assert::same(3, $w->count('audit_log', "action = 'item.change_status'"));
    });

    $discontinue = static function (World $w, int $item): \Tests\Support\Call {
        $w->do('admin', 'changeStatus', $item, ItemStatus::PhasingOut);

        return $w->call('admin', 'changeStatus', $item, ItemStatus::Discontinued);
    };

    foreach (['A' => 'standard', 'R' => 'átvételi', 'N' => 'NEW_PART'] as $location => $label) {
        $suite->integration("AC-28 Készlet {$label} helyen: a kivezetés elutasítva, a készlet megnevezve", static function (World $w) use ($discontinue, $location): void {
            $owner = $w->owner('T1');
            if ($location === 'A') {
                $item = $w->stocked($owner, 'P-1', 'A', 1);
            } elseif ($location === 'N') {
                $w->atNewPart($owner, $item = $w->item($owner, 'P-1'), 'N', 1);
            } else {
                $w->location('R', 'RECEIVING');
                $w->receive($owner, $item = $w->item($owner, 'P-1'), 'R', 1);
            }
            $e = $w->refused(ErrorCode::ItemNotClosable, $discontinue($w, $item));
            Assert::contains('készlet: 1 db', $e->getMessage());
        });
    }

    $suite->integration('AC-28 A kivezetés minden akadálya szerepel a válaszban', static function (World $w) use ($discontinue): void {
        [, $item] = $w->example();
        $w->do('trouble_shooter', 'startBlock', 'A', 'P-1', StockStatus::Available, 5, 'Z', StockStatus::Damaged);
        $w->reportNoFit();
        foreach (['openPick', 'openOrder', 'openNotice', 'openCount'] as $flag) {
            $w->modules->{$flag} = true;
        }
        $e = $w->refused(ErrorCode::ItemNotClosable, $discontinue($w, $item));
        Assert::same(
            ['STOCK', 'NO_FIT_REPORT', 'TRANSFER_TASK', 'PICK', 'ORDER', 'INBOUND_NOTICE', 'COUNT'],
            $e->details['obstacles'],
        );
    });

    foreach (['openPick' => 'szedés', 'openOrder' => 'rendelés', 'openNotice' => 'avizó', 'openCount' => 'leltár'] as $flag => $label) {
        $suite->integration("Nyitott {$label} önmagában is akadálya a kivezetésnek (3.6)", static function (World $w) use ($discontinue, $flag, $label): void {
            $w->modules->{$flag} = true;
            $e = $w->refused(ErrorCode::ItemNotClosable, $discontinue($w, $w->item($w->owner('T1'), 'P-1')));
            Assert::contains($label, $e->getMessage());
        });
    }

    /** Nulla standard készletű, összerendelt cikk; 5 darabja zárolt helyen áll. */
    $emptied = static function (World $w): int {
        $item = $w->stocked($w->owner('T1'), 'P-1', 'A', 5);
        $w->location('Z', 'BLOCKED');
        $task = $w->do('trouble_shooter', 'startBlock', 'A', 'P-1', StockStatus::Available, 5, 'Z', StockStatus::Damaged);
        $w->do('warehouse_worker', 'confirmBlock', $task->taskId, 'Z');

        return $item;
    };
    $release = static fn (World $w, int $item, string $location = 'A', bool $empty = true)
        => $w->call('trouble_shooter', 'releaseAssignment', $item, $location, $empty);

    $suite->integration('AC-29 Aktív és kifutó cikk összerendelése nem bontható fel', static function (World $w) use ($emptied, $release): void {
        $item = $emptied($w);
        $w->refused(ErrorCode::ItemStatusNotAllowed, $release($w, $item));
        $w->do('admin', 'changeStatus', $item, ItemStatus::PhasingOut);
        $w->refused(ErrorCode::ItemStatusNotAllowed, $release($w, $item));
    });

    $suite->integration('AC-30 Felbontás: a hely szabad, nincs mozgás, az audit_log rögzíti; zárolt készlet nem akadály', static function (World $w) use ($emptied, $release, $discontinue): void {
        $item = $emptied($w);
        $w->run($discontinue($w, $item));
        $movements = $w->count('stock_movements');
        $w->refused(ErrorCode::WrongLocation, $release($w, $item, 'Z'));

        $call = $release($w, $item);
        $w->run($call);

        Assert::same([null, null, null], [$w->assignedTo($item), $w->ownerOf('A'), $w->stock($item, 'A')]);
        Assert::same($movements, $w->count('stock_movements'));
        $audit = $w->rows("SELECT * FROM audit_log WHERE action = 'assignment.release'");
        Assert::same([1, $call->requestId->value], [count($audit), $audit[0]['request_id']]);
        Assert::same([5, 0], $w->stock($item, 'Z', 'DAMAGED'));
        // A felszabadult helyet más tulajdonos is megkaphatja.
        $w->stocked($w->owner('T2'), 'P-1', 'A', 2);
    });

    $suite->integration('AC-30 Felbontás elutasítva, ha közben áru érkezett vagy leltár folyik', static function (World $w) use ($emptied, $release, $discontinue): void {
        $item = $emptied($w);
        $w->run($discontinue($w, $item));
        $w->setLocationStatus('A', 'COUNTING');
        $w->refused(ErrorCode::ItemNotClosable, $release($w, $item));
        $w->setLocationStatus('A', 'ACTIVE');
        $w->location('R', 'RECEIVING');
        $w->receive($w->ownerOf('A'), $item, 'R', 1);
        $w->refused(ErrorCode::ItemNotClosable, $release($w, $item));
    });

    $suite->integration('Fizikailag nem üres helynél felbontás helyett leltárkérés készül (3.6)', static function (World $w) use ($emptied, $release, $discontinue): void {
        $item = $emptied($w);
        $w->run($discontinue($w, $item));
        $w->run($release($w, $item, empty: false));
        Assert::same('A', $w->assignedTo($item));
        Assert::same(['LOCATION_NOT_EMPTY'], $w->column('SELECT reason_code FROM count_requests'));
    });

    $suite->integration('Újraaktivált cikk meglévő összerendelése érvényes marad (3.6)', static function (World $w) use ($emptied, $discontinue): void {
        $item = $emptied($w);
        $w->run($discontinue($w, $item));
        $w->do('admin', 'changeStatus', $item, ItemStatus::Active);
        $w->location('R', 'RECEIVING');
        $w->receive($w->ownerOf('A'), $item, 'R', 3);
        $w->do('warehouse_worker', 'putAway', 'R', 'P-1', 3, 'A');
        Assert::same([3, 0], $w->stock($item, 'A'));
    });

    $suite->integration('Kifutó cikk készlete foglalható (3.6)', static function (World $w): void {
        [$owner, $item] = $w->example();
        $w->do('admin', 'changeStatus', $item, ItemStatus::PhasingOut);
        $w->run($w->reserveCall($owner, $item, 10));
        Assert::same([40, 40], $w->stock($item, 'A'));
    });
};
