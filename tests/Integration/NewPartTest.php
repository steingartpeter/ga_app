<?php

declare(strict_types=1);

use App\Domain\Item\ItemDimensions;
use App\Domain\Item\ItemStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\ForbiddenException;
use App\Domain\Shared\NotFoundException;
use App\Domain\Stock\StockStatus;
use App\Domain\User\Actor;
use App\Domain\User\Permission;
use Tests\Support\Assert;
use Tests\Support\Suite;
use Tests\Support\World;

/** Új cikk első elhelyezése (spec-01, 3.8) és a beszerzők jogai. */
return static function (Suite $suite): void {
    $suite->integration('AC-78 Kijelölés: a teljes mennyiség átkerül, és ugyanakkor létrejön az összerendelés; méretek nélkül elutasítva', static function (World $w): void {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1', measured: false);
        $w->location('L1');
        $w->atNewPart($owner, $item, 'N', 10);

        $w->refused(ErrorCode::ItemHasNoDimensions, $w->assignCall('N', 'P-1', 'L1'));
        $w->do('trouble_shooter', 'recordDimensions', $item, new ItemDimensions(400, 300, 200, 2500), null);
        $result = $w->run($w->assignCall('N', 'P-1', 'L1'));

        Assert::same([null, [10, 0], 'L1'], [$w->stock($item, 'N'), $w->stock($item, 'L1'), $w->assignedTo($item)]);
        Assert::same([null, $owner], [$w->ownerOf('N'), $w->ownerOf('L1')]);
        Assert::same([['N', 'AVAILABLE', -10], ['L1', 'AVAILABLE', 10]], $w->movements($result->operationId));
        Assert::same(1, $w->count('audit_log', "action = 'assignment.create'"));
    });

    $suite->integration('A méretek rögzítése és javítása naplózott, a régi és az új értékkel', static function (World $w): void {
        $item = $w->item($w->owner('T1'), 'P-1', measured: false);
        $w->do('trouble_shooter', 'recordDimensions', $item, new ItemDimensions(400, 300, 200, 2500), null);
        $w->do('trouble_shooter', 'recordDimensions', $item, new ItemDimensions(400, 300, 210, 2500), new ItemDimensions(400, 300, 200, 2500));
        Assert::same([[400, 300, 210, 2500]], array_map(
            array_values(...),
            $w->rows('SELECT length_mm, width_mm, height_mm, weight_g FROM items'),
        ));
        $audit = $w->rows("SELECT old_values, new_values FROM audit_log WHERE action = 'item.record_dimensions' ORDER BY id");
        Assert::same([null, 200, 210], [
            $audit[0]['old_values'],
            json_decode($audit[1]['old_values'], true)['height_mm'],
            json_decode($audit[1]['new_values'], true)['height_mm'],
        ]);
    });

    foreach (['nulla' => [0, 1, 1, 1], 'negatív' => [1, 1, 1, -5], 'túl nagy' => [1, 2_147_483_648, 1, 1]] as $case => $values) {
        $suite->unit("Hibás cikkméret elutasítva: {$case}", static function () use ($values): void {
            Assert::fails(ErrorCode::InvalidInput, static fn (): ItemDimensions => new ItemDimensions(...$values));
        });
    }

    $suite->integration('Új méret legfeljebb 999 999 lehet; a határérték még rögzíthető', static function (World $w): void {
        $item = $w->item($w->owner('T1'), 'P-1', measured: false);
        foreach (range(0, 3) as $field) {
            $values = [1, 1, 1, 1];
            $values[$field] = 1_000_000;
            $e = $w->refused(ErrorCode::InvalidInput, $w->call('trouble_shooter', 'recordDimensions', $item, new ItemDimensions(...$values), null));
            Assert::contains('legfeljebb 999 999', $e->getMessage());
        }
        $w->do('trouble_shooter', 'recordDimensions', $item, new ItemDimensions(999_999, 1, 1, 999_999), null);
    });

    $suite->integration('AC-79 NEW_PART készlet nem foglalható, akkor sem, ha a cikknek már van standard helye', static function (World $w): void {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        $w->location('L1');
        $w->atNewPart($owner, $item, 'N1', 10);
        $w->atNewPart($owner, $item, 'N2', 4);
        $w->refused(ErrorCode::ItemHasNoLocation, $w->reserveCall($owner, $item, 1));
        $w->run($w->assignCall('N1', 'P-1', 'L1'));
        $w->refused(ErrorCode::InsufficientStock, $w->reserveCall($owner, $item, 11));
        $w->run($w->reserveCall($owner, $item, 10));
        Assert::same([[10, 10], [4, 0]], [$w->stock($item, 'L1'), $w->stock($item, 'N2')]);
    });

    $suite->integration('AC-79 A dolgozó standard helyet nem jelölhet ki (403)', static function (World $w): void {
        $owner = $w->owner('T1');
        $w->location('L1');
        $w->atNewPart($owner, $w->item($owner, 'P-1'), 'N', 10);
        $e = $w->refused(ErrorCode::Forbidden, $w->assignCall('N', 'P-1', 'L1')->by($w->actor('warehouse_worker')));
        Assert::true($e instanceof ForbiddenException, 'A 403-nak megfelelő kivétel az elvárt.');
    });

    $suite->integration('AC-80 Felbontott, majd újra aktív cikk áruja csak NEW_PART helyre tárolható be', static function (World $w): void {
        $owner = $w->owner('T1');
        $item = $w->stocked($owner, 'P-1', 'A', 5);
        $w->location('Z', 'BLOCKED');
        $block = $w->do('trouble_shooter', 'startBlock', 'A', 'P-1', StockStatus::Available, 5, 'Z', StockStatus::Damaged);
        $w->do('warehouse_worker', 'confirmBlock', $block->taskId, 'Z');
        foreach ([ItemStatus::PhasingOut, ItemStatus::Discontinued] as $status) {
            $w->do('admin', 'changeStatus', $item, $status);
        }
        $w->do('trouble_shooter', 'releaseAssignment', $item, 'A', true);
        $w->do('admin', 'changeStatus', $item, ItemStatus::Active);
        $w->location('N', 'NEW_PART');
        $w->refused(ErrorCode::LocationWrongType, $w->receiveCall($owner, $item, 'A', 3));
        $w->receive($owner, $item, 'N', 3);
        Assert::same([[3, 0], null], [$w->stock($item, 'N'), $w->assignedTo($item)]);
    });

    $suite->integration('A másik NEW_PART helyen maradt áru a kijelölés után szabályos betárolással jut a standard helyre', static function (World $w): void {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        $w->location('L1');
        $w->location('L2');
        $w->atNewPart($owner, $item, 'N1', 10);
        $w->atNewPart($owner, $item, 'N2', 4);
        $w->refused(ErrorCode::ItemHasNoLocation, $w->call('warehouse_worker', 'putAway', 'N2', 'P-1', 4, 'N1'));
        $w->run($w->assignCall('N1', 'P-1', 'L1'));

        $e = $w->refused(ErrorCode::ItemHasLocation, $w->assignCall('N2', 'P-1', 'L2'));
        Assert::same('L1', $e->details['expected_location']);
        $e = $w->refused(ErrorCode::WrongLocation, $w->call('warehouse_worker', 'putAway', 'N2', 'P-1', 4, 'N1'));
        Assert::same('L1', $e->details['expected_location']);
        $w->do('warehouse_worker', 'putAway', 'N2', 'P-1', 3, 'L1');
        $w->do('warehouse_worker', 'putAway', 'N2', 'P-1', 1, 'L1');
        Assert::same([[14, 0], null, null], [$w->stock($item, 'L1'), $w->stock($item, 'N2'), $w->ownerOf('N2')]);
    });

    $suite->integration('Kijelölés csak NEW_PART helyről, szabad STORAGE helyre és nem kivezetett cikkre lehetséges', static function (World $w): void {
        [$owner, ] = $w->example();
        $item = $w->item($owner, 'P-2');
        $w->receive($owner, $item, 'Z', 5, StockStatus::Damaged);
        $w->refused(ErrorCode::LocationWrongType, $w->assignCall('Z', 'P-2', 'B'));
        $w->atNewPart($owner, $item, 'N', 5);
        // Létező, de nem ezen a helyen álló cikk.
        $w->item($owner, 'P-3');
        $w->refused(ErrorCode::WrongItem, $w->assignCall('N', 'P-3', 'B'));
        $w->location('N2', 'NEW_PART');
        foreach (['A' => ErrorCode::LocationNotFree, 'N2' => ErrorCode::LocationWrongType, 'Z' => ErrorCode::LocationWrongType] as $target => $code) {
            $w->refused($code, $w->assignCall('N', 'P-2', $target));
        }
        $w->setItemStatus($item, 'DISCONTINUED');
        $w->refused(ErrorCode::ItemStatusNotAllowed, $w->assignCall('N', 'P-2', 'B'));
        $w->setItemStatus($item, 'PHASING_OUT');
        $w->run($w->assignCall('N', 'P-2', 'B'));
    });

    $suite->integration('Nyitott zárolás mellett a teljes mennyiség nem vihető el, a lemondás után igen', static function (World $w): void {
        $owner = $w->owner('T1');
        $w->location('L1');
        $w->location('Z', 'BLOCKED');
        $w->atNewPart($owner, $w->item($owner, 'P-1'), 'N', 10);
        $block = $w->do('trouble_shooter', 'startBlock', 'N', 'P-1', StockStatus::Available, 2, 'Z', StockStatus::Damaged);
        $e = $w->refused(ErrorCode::OpenTaskOnLocation, $w->assignCall('N', 'P-1', 'L1'));
        Assert::same([$block->taskId], $e->details['task_ids']);
        $w->do('trouble_shooter', 'cancelBlocking', $block->taskId);
        $w->run($w->assignCall('N', 'P-1', 'L1'));
    });

    $suite->integration('NEW_PART helyen két tulajdonos áruja nem állhat, és a másik nem derül ki (3.8)', static function (World $w): void {
        [$t1, $t2] = [$w->owner('T1'), $w->owner('T2')];
        $w->atNewPart($t1, $w->item($t1, 'P-1'), 'N', 1);
        $e = $w->refused(ErrorCode::LocationNotUsable, $w->receiveCall($t2, $w->item($t2, 'P-1'), 'N', 1));
        Assert::notContains('T1', $e->getMessage() . json_encode($e->details));
    });

    $suite->integration('AC-81 Beszerző csak a hozzárendelt tulajdonosok cikkét kezeli, a beszerzési vezető mindet', static function (World $w): void {
        $owners = array_map($w->owner(...), ['T1', 'T2', 'T3']);
        $items = array_map(static fn (int $owner): int => $w->item($owner, 'P-1'), $owners);
        $purchaser = static fn (Permission ...$extra): Actor => new Actor(
            $w->userId(),
            [Permission::ItemManage, Permission::StockView, ...$extra],
            [$owners[0], $owners[1]],
        );
        // A harmadiknak más szerepkörből olvasási joga is van minden tulajdonosra.
        $purchasers = [$purchaser(), $purchaser(), $purchaser(Permission::StockViewAll)];
        $change = static fn (Actor $actor, int $item, ItemStatus $status): mixed => $w->run(
            $w->call('admin', 'changeStatus', $item, $status)->by($actor),
        );
        foreach ($purchasers as $n => $actor) {
            foreach ([0, 1] as $i) {
                $change($actor, $items[$i], ItemStatus::PhasingOut);
                $change($actor, $items[$i], ItemStatus::Active);
                $w->run($w->call('admin', 'create', $owners[$i], "UJ-{$n}", 'Szűrő')->by($actor));
            }
            foreach ([$items[2], 999_999_999] as $unknown) {
                $e = $w->refused(ErrorCode::ItemNotFound, $w->call('admin', 'changeStatus', $unknown, ItemStatus::PhasingOut)->by($actor));
                Assert::true($e instanceof NotFoundException, 'A 404-nek megfelelő kivétel az elvárt.');
                Assert::same(['A cikk nem található.', []], [$e->getMessage(), $e->details]);
            }
            $w->refused(ErrorCode::OwnerNotFound, $w->call('admin', 'create', $owners[2], 'UJ', 'Szűrő')->by($actor));
        }
        foreach ($items as $item) {
            $change($w->actor('purchasing_manager'), $item, ItemStatus::PhasingOut);
        }
    });
};
