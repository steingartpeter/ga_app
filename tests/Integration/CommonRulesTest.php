<?php

declare(strict_types=1);

use App\Domain\Shared\DomainException;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\ForbiddenException;
use App\Domain\Shared\NotFoundException;
use App\Domain\Stock\StockStatus;
use Tests\Support\Assert;
use Tests\Support\Call;
use Tests\Support\InjectedFault;
use Tests\Support\Operations;
use Tests\Support\Services;
use Tests\Support\Suite;
use Tests\Support\World;

/** Szabályok, amelyek minden nyilvános műveletre érvényesek: jogosultság, elkülönítés, atomicitás, ismétlés. */
return static function (Suite $suite): void {
    $roles = ['admin', 'warehouse_manager', 'warehouse_worker', 'trouble_shooter', 'owner_user', 'auditor',
        'purchaser', 'purchasing_manager'];

    $suite->unit('A közös szabályok tesztjei minden nyilvános service-metódust lefednek', static function (): void {
        $public = [];
        foreach (Services::CLASSES as $class) {
            foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if (!$method->isConstructor()) {
                    $public[] = $method->getName();
                }
            }
        }
        $covered = array_values(array_unique(array_column(Operations::all(), 'method')));
        sort($public);
        sort($covered);
        Assert::same($public, $covered);
    });

    foreach (Operations::all() as $name => ['method' => $method, 'roles' => $allowed, 'prepare' => $prepare]) {
        $ac = in_array($method, ['resolveNoFit', 'startTransfer'], true) ? 'AC-18 ' : '';
        $suite->integration("{$ac}Jogosultság: {$name}", static function (World $w) use ($roles, $allowed, $prepare): void {
            $call = $prepare($w);
            foreach (array_diff($roles, $allowed) as $role) {
                $before = $w->snapshot();
                $actor = $w->actor($role);
                $before['users'] = $w->snapshot()['users'];
                Assert::throws(ForbiddenException::class, static fn (): mixed => $w->run($call->by($actor)));
                $w->assertUnchanged($before, "A(z) {$role} tiltott kérése változást hagyott");
            }
            foreach ($allowed as $role) {
                // Jogosult szerepkörnél a művelet sikerülhet, vagy a korábbi siker miatt üzleti hibát adhat.
                try {
                    $w->run($call->by($w->actor($role))->withNewRequestId());
                } catch (DomainException $e) {
                    Assert::true($role !== $allowed[0], "{$role}: {$e->getMessage()}");
                    Assert::true(!$e instanceof ForbiddenException, "A(z) {$role} szerepkörnek joga van a művelethez.");
                }
            }
        });

        // A felhasználó nem tulajdonoshoz kötött rekord, ezért ott nincs mit elkülöníteni.
        if (!in_array($method, Operations::USER_METHODS, true)) {
            $suite->integration("AC-03 Elkülönítés, idegen tulajdonos rekordja nem található: {$name}", static function (World $w) use ($method, $prepare): void {
                $call = $prepare($w);
                $ownerId = $w->column("SELECT id FROM owners WHERE code = 'T1'")[0];
                $stranger = $w->actorLimitedTo($w->owner('T2'));
                $e = $w->refused(Operations::notFoundCode($method), $call->by($stranger));
                Assert::true($e instanceof NotFoundException, 'A 404-nek megfelelő kivétel az elvárt.');
                Assert::same([], $e->details);
                Assert::notContains('T1', $e->getMessage());

                // Ellenpróba: ugyanezekkel a jogokkal, de a saját tulajdonosára a művelet sikerül.
                $insider = $w->actorLimitedTo($ownerId);
                if ($method === 'confirmTransfer') {
                    // Igazolni csak a feladat végrehajtója tud, ezért előbb átveszi.
                    $w->run($w->call('warehouse_worker', 'pickUpTransfer', $call->arguments[0], 'A', true)->by($insider));
                }
                $w->run($call->by($insider));
            });
        }

        $suite->integration("AC-37 Atomicitás, hiba bármely utasítás után: {$name}", static function (World $w) use ($prepare): void {
            $call = $prepare($w);
            $before = $w->snapshot();
            $hook = $w->environment->hook;
            for ($failAt = 1; ; $failAt++) {
                $count = 0;
                $hook->after = static function (string $sql) use (&$count, $failAt): void {
                    if (++$count === $failAt) {
                        throw new InjectedFault($sql);
                    }
                };
                try {
                    $w->run($call);
                    break; // Minden utasítás sorra került: a művelet végül hiba nélkül lefutott.
                } catch (InjectedFault $e) {
                    $hook->after = null;
                    $w->assertUnchanged($before, "Részleges könyvelés a(z) {$failAt}. utasítás után ({$e->getMessage()})");
                }
            }
            Assert::true($failAt > 3, 'Az utasításfigyelő nem látta a művelet utasításait.');
        });

        if (in_array($method, [...Operations::ITEM_METHODS, ...Operations::USER_METHODS], true)) {
            continue; // A cikktörzs és a felhasználókezelés műveletei nem kapnak kérésazonosítót.
        }

        $suite->integration("AC-09 Ismételt kérés az eredeti eredményt adja, új könyvelés nélkül: {$name}", static function (World $w) use ($prepare): void {
            $call = $prepare($w);
            $first = $w->run($call);
            $before = $w->snapshot();
            Assert::same($first->toArray(), $w->run($call)->toArray(), 'Az ismétlés eredménye');
            $w->assertUnchanged($before, 'Az ismétlés könyvelt');
        });
    }

    $suite->integration('AC-37 A csatlakozó modul hibája az áthelyezés igazolását teljesen visszagörgeti', static function (World $w): void {
        $call = Operations::all()['áthelyezés igazolása eltéréssel (AC-37)']['prepare']($w);
        $before = $w->snapshot();
        $w->modules->failing = true;
        Assert::throws(InjectedFault::class, static fn (): mixed => $w->run($call));
        $w->assertUnchanged($before, 'Részleges könyvelés');
        $w->modules->failing = false;
        $w->run($call);
    });

    $suite->integration('AC-37 A rendelési modul hibája a foglalást visszagörgeti', static function (World $w): void {
        [$owner, $item] = $w->example();
        $w->modules->failing = true;
        foreach ([$w->reserveCall($owner, $item, 5), $w->releaseCall($owner, $item, 5)] as $call) {
            $before = $w->snapshot();
            Assert::throws(InjectedFault::class, static fn (): mixed => $w->run($call));
            $w->assertUnchanged($before, 'Részleges foglalás');
        }
    });

    $unpack = static function (World $w): Call {
        $w->example();

        return $w->unpackCall(10);
    };

    $suite->integration('AC-09 Azonos kérésazonosító eltérő tartalommal elutasítva', static function (World $w) use ($unpack): void {
        $call = $unpack($w);
        $w->run($call);
        $w->refused(ErrorCode::RequestIdReused, new Call(
            $call->actor, 'receive', [$w->openPackage, 'P-1', 'A', 11, StockStatus::Available], $call->requestId,
        ));
    });

    $suite->integration('AC-09 Azonos kérésazonosító eltérő művelettel elutasítva', static function (World $w) use ($unpack): void {
        $call = $unpack($w);
        $w->run($call);
        $w->refused(ErrorCode::RequestIdReused, new Call(
            $call->actor, 'reportNoFit', [$w->openPackage, 'P-1', 10], $call->requestId,
        ));
    });

    $suite->integration('AC-09 Azonos kérésazonosító eltérő felhasználóval elutasítva', static function (World $w) use ($unpack): void {
        $call = $unpack($w);
        $w->run($call);
        $w->refused(ErrorCode::RequestIdReused, $call->by($w->actorLimitedTo($w->ownerOf('A'))));
    });

    $suite->integration('AC-09 A kérésazonosító kis- és nagybetűs alakja ugyanaz a kérés', static function (World $w) use ($unpack): void {
        $call = $unpack($w);
        $w->run($call);
        $before = $w->snapshot();
        $upper = new \App\Domain\Shared\RequestId(strtoupper($call->requestId->value));
        $w->run(new Call($call->actor, $call->method, $call->arguments, $upper));
        $w->assertUnchanged($before, 'Az ismétlés könyvelt');
    });

    $suite->integration('Hibával végződött kérés ugyanazzal az azonosítóval megismételhető', static function (World $w) use ($unpack): void {
        $call = $unpack($w);
        $w->setLocationStatus('A', 'LOCKED');
        $w->refused(ErrorCode::LocationStatusNotAllowed, $call);
        $w->setLocationStatus('A', 'ACTIVE');
        $w->run($call);
    });

    $suite->integration('AC-03 Idegen és nem létező rekord azonos választ ad', static function (World $w): void {
        [$owner, $item] = $w->example();
        $task = $w->do('warehouse_manager', 'startTransfer', $item, 'B')->taskId;
        $foreign = $w->stocked($w->owner('T3'), 'P-9', 'D', 5);
        $package = $w->package($w->ownerOf('D'), [[$foreign, 5]]);
        $report = $w->do('warehouse_worker', 'reportNoFit', $package, 'P-9', 5)->reportId;
        $stranger = $w->actorLimitedTo($w->owner('T2'));
        $pairs = [
            [['startTransfer', $item, 'C'], ['startTransfer', 999_999_999, 'C']],
            [['pickUpTransfer', $task, 'A'], ['pickUpTransfer', 999_999_999, 'A']],
            [['cancelNoFitReport', $report], ['cancelNoFitReport', 999_999_999]],
            [['reportNoFit', $package, 'P-9', 1], ['reportNoFit', 999_999_999, 'P-9', 1]],
            [['finishPackage', $package], ['finishPackage', 999_999_999]],
            [['reopenPackage', $package], ['reopenPackage', 999_999_999]],
            [['receive', $package, 'P-9', 'D', 1], ['receive', 999_999_999, 'P-9', 'D', 1]],
        ];
        foreach ($pairs as $pair) {
            $answers = [];
            foreach ($pair as $arguments) {
                $call = new Call($stranger, array_shift($arguments), $arguments, Call::newRequestId());
                $e = Assert::throws(NotFoundException::class, static fn (): mixed => $w->run($call));
                $answers[] = [$e->errorCode->value, $e->getMessage(), $e->details];
            }
            Assert::same($answers[1], $answers[0]);
        }
    });

    $suite->integration('AC-03 Saját tulajdonossal megadott idegen cikk nem található', static function (World $w): void {
        [, $item] = $w->example();
        $t2 = $w->owner('T2');
        $w->location('N', 'NEW_PART');
        $own = $w->package($t2, [[$w->item($t2, 'P-2'), 1]]);
        $w->refused(ErrorCode::ItemNotOnNotice, $w->call('warehouse_worker', 'receive', $own, 'P-1', 'N', 1));
        $w->refused(ErrorCode::ItemNotFound, $w->reserveCall($t2, $item, 1));
    });

    $suite->integration('AC-03 Idegen tulajdonos célhelye nem található a korlátozott felhasználónak', static function (World $w): void {
        [$owner, $item] = $w->example();
        $w->stocked($w->owner('T2'), 'P-1', 'D', 5);
        $w->refused(
            ErrorCode::LocationNotFound,
            $w->call('warehouse_manager', 'startTransfer', $item, 'D')->by($w->actorLimitedTo($owner)),
        );
    });
};
