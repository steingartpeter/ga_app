<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Inbound\ManualPackage;
use App\Domain\Item\ItemDimensions;
use App\Domain\Item\ItemStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Stock\StockStatus;

/**
 * Minden nyilvános művelet egy végrehajtható példával. A jogosultsági, elkülönítési, atomicitási és
 * ismétlési tesztek ezen mennek végig; a szerepkörök a specifikáció 2. szakaszából valók.
 */
final class Operations
{
    private const string WORKER = 'warehouse_worker';
    private const string MANAGER = 'warehouse_manager';
    private const string SHOOTER = 'trouble_shooter';
    /** Az átvétel és a betárolás szerepkörei. */
    private const array DOCK_ROLES = [self::WORKER, self::SHOOTER, self::MANAGER, 'admin'];

    /** A cikktörzs műveletei; kérésazonosítót nem kapnak. */
    public const array ITEM_METHODS = ['create', 'changeStatus', 'recordDimensions'];
    private const array ITEM_ROLES = ['admin', 'purchasing_manager', 'purchaser'];

    /** Felhasználókezelés: tulajdonoshoz nem kötött, és kérésazonosítót nem kap. */
    public const array USER_METHODS = [
        'createUser', 'updateUser', 'deactivateUser', 'reactivateUser', 'issueTemporaryPassword', 'unlockUser',
    ];

    /** @return array<string, array{method: string, roles: list<string>, prepare: callable(World): Call}> */
    public static function all(): array
    {
        $transfer = static function (World $w, bool $pickedUp): int {
            $w->example();
            $taskId = $w->do(self::MANAGER, 'startTransfer', self::item($w), 'B')->taskId;
            if ($pickedUp) {
                $w->pickUp($taskId);
            }

            return $taskId;
        };
        $block = static function (World $w): int {
            $w->example();

            return $w->do(self::MANAGER, 'startBlock', 'A', 'P-1', StockStatus::Available, 5, 'Z', StockStatus::Damaged)
                ->taskId;
        };
        $blocked = static fn (World $w): mixed => $w->do(self::WORKER, 'confirmBlock', $block($w), 'Z');
        $discontinued = static function (World $w): int {
            [$ownerId, $itemId] = [$w->owner('T1'), 0];
            $itemId = $w->stocked($ownerId, 'P-1', 'A', 5);
            $w->location('Z', 'BLOCKED');
            $taskId = $w->do(
                self::MANAGER, 'startBlock', 'A', 'P-1', StockStatus::Available, 5, 'Z', StockStatus::Damaged,
            )->taskId;
            $w->do(self::WORKER, 'confirmBlock', $taskId, 'Z');
            $w->do('admin', 'changeStatus', $itemId, ItemStatus::PhasingOut);
            $w->do('admin', 'changeStatus', $itemId, ItemStatus::Discontinued);

            return $itemId;
        };

        /** Átvett kolli: P-1 6 darab, P-2 4 darab várt; az avizó RECEIVING. */
        $arrived = static function (World $w): int {
            $ownerId = $w->owner('T1');
            $w->location('N', 'NEW_PART');

            return $w->package($ownerId, [[$w->item($ownerId, 'P-1'), 6], [$w->item($ownerId, 'P-2'), 4]]);
        };
        /** A fenti kolli hiányos átvétellel befejezve. */
        $discrepancy = static function (World $w) use ($arrived): int {
            $packageId = $arrived($w);
            $w->do(self::WORKER, 'receive', $packageId, 'P-1', 'N', 6);
            $w->finishShipment($w->shipmentOf($packageId));

            return $w->noticeOf($packageId);
        };
        $announced = static function (World $w): int {
            $ownerId = $w->owner('T1');

            return $w->package($ownerId, [[$w->item($ownerId, 'P-1'), 6]], arrived: false);
        };
        $manual = static function (World $w): int {
            $ownerId = $w->owner('T1');
            $w->item($ownerId, 'P-1');

            return $w->do(
                self::MANAGER, 'createManualShipment', $ownerId, 'KEZI-1', [new ManualPackage('K-1', ['P-1'], 'SZLA-1')],
            )->shipmentId;
        };

        /** Egy raktári dolgozó fiókja, amelyet a művelet módosít. */
        $account = static function (World $w, string $status = 'ACTIVE'): int {
            $userId = $w->userId();
            $w->sql('INSERT INTO user_roles SELECT ?, id FROM roles WHERE code = ?', [$userId, self::WORKER]);
            $w->sql('UPDATE users SET status = ? WHERE id = ?', [$status, $userId]);

            return $userId;
        };
        $users = static fn (string $method, callable $arguments, string $status = 'ACTIVE'): array => self::entry(
            $method,
            ['admin'],
            static fn (World $w): Call => $w->call('admin', $method, ...$arguments($w, $account($w, $status))),
        );

        return [
            'felhasználó felvétele' => $users(
                'createUser',
                static fn (World $w, int $id): array => ['uj.kollega', 'Új Kolléga', ['purchaser'], [$w->owner('T1')]],
            ),
            'felhasználó módosítása' => $users(
                'updateUser',
                static fn (World $w, int $id): array => [$id, 1, 'Új Név', ['purchaser', 'auditor'], [$w->owner('T1')]],
            ),
            'felhasználó inaktiválása' => $users('deactivateUser', static fn (World $w, int $id): array => [$id, 1]),
            'felhasználó visszaállítása' => $users(
                'reactivateUser',
                static fn (World $w, int $id): array => [$id, 1],
                'INACTIVE',
            ),
            'ideiglenes jelszó' => $users('issueTemporaryPassword', static fn (World $w, int $id): array => [$id, 1]),
            'belépési zárolás feloldása' => $users('unlockUser', static fn (World $w, int $id): array => [$id]),
            'kolli átvétele' => self::entry('arrivePackage', self::DOCK_ROLES, static function (World $w) use ($announced): Call {
                $packageId = $announced($w);

                return $w->arriveCall($w->shipmentOf($packageId), 'K-1');
            }),
            'kolli átvételének visszavonása' => self::entry(
                'undoArrival',
                self::DOCK_ROLES,
                static fn (World $w): Call => $w->call(self::WORKER, 'undoArrival', $arrived($w)),
            ),
            'kolli kész' => self::entry(
                'finishPackage',
                self::DOCK_ROLES,
                static fn (World $w): Call => $w->call(self::WORKER, 'finishPackage', $arrived($w)),
            ),
            'kész kolli újranyitása' => self::entry('reopenPackage', self::DOCK_ROLES, static function (World $w) use ($arrived): Call {
                $packageId = $arrived($w);
                $w->do(self::WORKER, 'finishPackage', $packageId);

                return $w->call(self::WORKER, 'reopenPackage', $packageId);
            }),
            'ismeretlen áru jelzése' => self::entry(
                'reportUnknownGoods',
                self::DOCK_ROLES,
                static function (World $w) use ($arrived): Call {
                    $packageId = $arrived($w);

                    return $w->call(
                        self::WORKER, 'reportUnknownGoods', $w->noticeOf($packageId), 'Címke nélküli doboz', 2, $packageId,
                    );
                },
            ),
            'átvétel befejezése' => self::entry('finishReceiving', self::DOCK_ROLES, static function (World $w) use ($arrived): Call {
                $packageId = $arrived($w);
                $w->do(self::WORKER, 'receive', $packageId, 'P-1', 'N', 6);
                $w->location('N2', 'NEW_PART');
                $w->do(self::WORKER, 'receive', $packageId, 'P-2', 'N2', 4);
                $w->do(self::WORKER, 'finishPackage', $packageId);

                return $w->call(self::WORKER, 'finishReceiving', $w->shipmentOf($packageId));
            }),
            'kézi szállítmány' => self::entry(
                'createManualShipment',
                [self::SHOOTER, self::MANAGER],
                static function (World $w): Call {
                    $ownerId = $w->owner('T1');
                    $w->item($ownerId, 'P-1');

                    return $w->call(
                        self::SHOOTER, 'createManualShipment', $ownerId, 'KEZI-1',
                        [new ManualPackage('K-1', ['P-1'], 'SZLA-1'), new ManualPackage('K-2', [], 'SZLA-1')],
                    );
                },
            ),
            'listán nem szereplő kolli' => self::entry(
                'addPackage',
                [self::SHOOTER, self::MANAGER],
                static fn (World $w): Call => $w->call(
                    self::SHOOTER, 'addPackage', $w->noticeOf($arrived($w)), new ManualPackage('K-9', ['P-1']),
                ),
            ),
            'nem avizált tétel' => self::entry(
                'addLine',
                [self::SHOOTER, self::MANAGER],
                static function (World $w) use ($arrived): Call {
                    $packageId = $arrived($w);
                    $w->item($w->ownerId('T1'), 'P-3');

                    return $w->call(self::SHOOTER, 'addLine', $packageId, 'P-3');
                },
            ),
            'ismeretlenáru-jelzés lezárása' => self::entry(
                'resolveUnknownGoods',
                [self::SHOOTER, self::MANAGER],
                static function (World $w) use ($arrived): Call {
                    $id = $w->do(self::WORKER, 'reportUnknownGoods', $w->noticeOf($arrived($w)), 'Doboz', 2)->unknownGoodsId;

                    return $w->call(self::SHOOTER, 'resolveUnknownGoods', $id, 'A fuvarozó visszavitte');
                },
            ),
            'eltérés lezárása' => self::entry(
                'closeDiscrepancy',
                [self::SHOOTER, self::MANAGER],
                static fn (World $w): Call => $w->call(self::MANAGER, 'closeDiscrepancy', $discrepancy($w), 'Hiányzik'),
            ),
            'visszaadás átvételre' => self::entry(
                'reopen',
                [self::SHOOTER, self::MANAGER],
                static fn (World $w): Call => $w->call(self::MANAGER, 'reopen', $discrepancy($w)),
            ),
            'kézi avizó megszüntetése' => self::entry(
                'cancelManualNotice',
                [self::SHOOTER, self::MANAGER],
                static function (World $w) use ($manual): Call {
                    $shipmentId = $manual($w);
                    $noticeId = array_key_first(
                        $w->arrive($shipmentId, 'K-1')->notices,
                    );

                    return $w->call(self::MANAGER, 'cancelManualNotice', $noticeId, 'Téves felvétel');
                },
            ),
            'meg nem érkezett szállítmány lezárása' => self::entry(
                'closeNotArrived',
                [self::SHOOTER, self::MANAGER],
                static fn (World $w): Call => $w->call(
                    self::MANAGER, 'closeNotArrived', $w->shipmentOf($announced($w)), 'Nem érkezett meg',
                ),
            ),
            'szállítmány visszavonása' => self::entry(
                'cancelShipment',
                [self::SHOOTER, self::MANAGER],
                static fn (World $w): Call => $w->call(
                    self::MANAGER, 'cancelShipment', $w->shipmentOf($announced($w)), 'Tévesen küldött',
                ),
            ),
            'téves átvétel javítása' => self::entry(
                'correctReceipt',
                [self::SHOOTER, self::MANAGER],
                static function (World $w) use ($arrived): Call {
                    $receiptId = $w->do(self::WORKER, 'receive', $arrived($w), 'P-1', 'N', 6)->receiptId;

                    return $w->call(self::SHOOTER, 'correctReceipt', $receiptId, 5, 'Elszámolás');
                },
            ),
            'téves átvétel leltárkéréssel' => self::entry(
                'correctReceipt',
                [self::SHOOTER, self::MANAGER],
                static function (World $w) use ($arrived): Call {
                    $receiptId = $w->do(self::WORKER, 'receive', $arrived($w), 'P-1', 'N', 6)->receiptId;
                    $w->location('A');
                    $w->run($w->assignCall('N', 'P-1', 'A'));

                    return $w->call(self::SHOOTER, 'correctReceipt', $receiptId, 5, 'Elszámolás', 'A');
                },
            ),
            'betárolás a kolliból' => self::entry('receive', self::DOCK_ROLES, static function (World $w): Call {
                $w->example();

                return $w->call(self::WORKER, 'receive', $w->openPackage, 'P-1', 'A', 7, StockStatus::Available);
            }),
            'betárolás a kolliból új cikk helyére' => self::entry(
                'receive',
                self::DOCK_ROLES,
                static fn (World $w): Call => $w->call(
                    self::WORKER, 'receive', $arrived($w), 'P-1', 'N', 6, StockStatus::Available,
                ),
            ),
            'új cikk maradékának betárolása' => self::entry('putAway', self::DOCK_ROLES, static function (World $w): Call {
                $ownerId = $w->owner('T1');
                $w->location('A');
                $itemId = $w->item($ownerId, 'P-1');
                $w->atNewPart($ownerId, $itemId, 'N', 10);
                $w->atNewPart($ownerId, $itemId, 'N2', 5);
                $w->run($w->assignCall('N', 'P-1', 'A'));

                return $w->call(self::WORKER, 'putAway', 'N2', 'P-1', 5, 'A');
            }),
            'standard hely kijelölése' => self::entry(
                'assignStandardLocation',
                [self::SHOOTER],
                static function (World $w): Call {
                    $ownerId = $w->owner('T1');
                    $w->location('A');
                    $w->atNewPart($ownerId, $w->item($ownerId, 'P-1'), 'N', 10);

                    return $w->assignCall('N', 'P-1', 'A');
                },
            ),
            '„nem fér el” jelzés' => self::entry('reportNoFit', self::DOCK_ROLES, static function (World $w): Call {
                $w->example();

                return $w->call(self::WORKER, 'reportNoFit', $w->openPackage, 'P-1', 60);
            }),
            'jelzés visszavonása' => self::entry(
                'cancelNoFitReport',
                self::DOCK_ROLES,
                static function (World $w): Call {
                    $w->example();

                    return $w->call(self::WORKER, 'cancelNoFitReport', $w->reportNoFit());
                },
            ),
            '„nem fér el” rendezése' => self::entry('resolveNoFit', [self::SHOOTER], static function (World $w): Call {
                $w->example();

                return $w->call(self::SHOOTER, 'resolveNoFit', $w->reportNoFit(), 'B');
            }),
            'áthelyezés indítása' => self::entry(
                'startTransfer',
                [self::SHOOTER, self::MANAGER],
                static function (World $w): Call {
                    [, $itemId] = $w->example();

                    return $w->call(self::MANAGER, 'startTransfer', $itemId, 'B');
                },
            ),
            'áthelyezés átvétele másik dolgozótól' => self::entry(
                'pickUpTransfer',
                [self::WORKER],
                static function (World $w) use ($transfer): Call {
                    $taskId = $transfer($w, false);
                    $other = new Call(
                        $w->actorLimitedTo($w->ownerOf('A')), 'pickUpTransfer', [$taskId, 'A'], Call::newRequestId(),
                    );
                    $w->run($other);

                    return $w->call(self::WORKER, 'pickUpTransfer', $taskId, 'A', true);
                },
            ),
            'célhely módosítása' => self::entry(
                'changeTransferTarget',
                [self::SHOOTER, self::MANAGER],
                static fn (World $w): Call => $w->call(self::SHOOTER, 'changeTransferTarget', $transfer($w, true), 'C'),
            ),
            'korábbi célhely ürességének igazolása' => self::entry(
                'confirmPreviousTargetEmpty',
                [self::WORKER],
                static function (World $w) use ($transfer): Call {
                    $taskId = $transfer($w, true);
                    $w->do(self::SHOOTER, 'changeTransferTarget', $taskId, 'C');

                    return $w->call(self::WORKER, 'confirmPreviousTargetEmpty', $taskId, 'B');
                },
            ),
            'áthelyezés igazolása eltéréssel (AC-37)' => self::entry(
                'confirmTransfer',
                [self::WORKER],
                static fn (World $w): Call => $w->call(
                    self::WORKER, 'confirmTransfer', $transfer($w, true), 'A', 'P-1', 'B', true, 39,
                ),
            ),
            'jelzésből indult áthelyezés lemondása' => self::entry(
                'cancelTransfer',
                [self::SHOOTER, self::MANAGER],
                static function (World $w): Call {
                    $w->example();

                    return $w->call(self::SHOOTER, 'cancelTransfer', $w->resolveNoFit());
                },
            ),
            'zárolás indítása' => self::entry(
                'startBlock',
                [self::SHOOTER, self::MANAGER],
                static function (World $w): Call {
                    $w->example();

                    return $w->call(
                        self::MANAGER, 'startBlock', 'A', 'P-1', StockStatus::Available, 5, 'Z', StockStatus::Damaged,
                    );
                },
            ),
            'zárolás igazolása' => self::entry(
                'confirmBlock',
                [self::WORKER, self::SHOOTER, self::MANAGER],
                static fn (World $w): Call => $w->call(self::WORKER, 'confirmBlock', $block($w), 'Z'),
            ),
            'zárolás lemondása' => self::entry(
                'cancelBlocking',
                [self::SHOOTER, self::MANAGER],
                static fn (World $w): Call => $w->call(self::MANAGER, 'cancelBlocking', $block($w)),
            ),
            'feloldás indítása' => self::entry(
                'startUnblock',
                [self::SHOOTER, self::MANAGER],
                static function (World $w) use ($blocked): Call {
                    $blocked($w);

                    return $w->call(self::MANAGER, 'startUnblock', 'Z', 'P-1', StockStatus::Damaged, 5);
                },
            ),
            'feloldás igazolása' => self::entry(
                'confirmUnblock',
                [self::WORKER, self::SHOOTER, self::MANAGER],
                static function (World $w) use ($blocked): Call {
                    $blocked($w);
                    $taskId = $w->do(self::MANAGER, 'startUnblock', 'Z', 'P-1', StockStatus::Damaged, 5)->taskId;

                    return $w->call(self::WORKER, 'confirmUnblock', $taskId, 'A');
                },
            ),
            'selejtezés' => self::entry('scrap', [self::MANAGER], static function (World $w) use ($blocked): Call {
                $blocked($w);

                return $w->call(self::MANAGER, 'scrap', 'Z', 'P-1', StockStatus::Damaged, 5, 'Eltört');
            }),
            'foglalás' => self::entry('reserve', [], static function (World $w): Call {
                return $w->reserveCall(...[...$w->example(), 10]);
            }),
            'foglalás oldása' => self::entry('releaseReservation', [], static function (World $w): Call {
                return $w->releaseCall(...[...$w->example(), 10]);
            }),
            'összerendelés felbontása' => self::entry(
                'releaseAssignment',
                [self::SHOOTER],
                static fn (World $w): Call => $w->call(self::SHOOTER, 'releaseAssignment', $discontinued($w), 'A', true),
            ),
            'cikk felvétele' => self::entry('create', self::ITEM_ROLES, static function (World $w): Call {
                return $w->call('admin', 'create', $w->owner('T1'), 'P-1', 'Próbacikk');
            }),
            'cikk állapotváltása' => self::entry('changeStatus', self::ITEM_ROLES, static function (World $w): Call {
                return $w->call('admin', 'changeStatus', $w->item($w->owner('T1'), 'P-1'), ItemStatus::PhasingOut);
            }),
            'cikk méreteinek rögzítése' => self::entry(
                'recordDimensions',
                [self::SHOOTER],
                static fn (World $w): Call => $w->call(
                    self::SHOOTER, 'recordDimensions', $w->item($w->owner('T1'), 'P-1', measured: false),
                    new ItemDimensions(400, 300, 200, 2500), null,
                ),
            ),
        ];
    }

    /** A nem látható rekord hibakódja: a művelet belépési adata szerint. */
    public static function notFoundCode(string $method): ErrorCode
    {
        return match ($method) {
            'create', 'createManualShipment' => ErrorCode::OwnerNotFound,
            'receive', 'undoArrival', 'finishPackage', 'reopenPackage', 'addLine', 'reportNoFit'
                => ErrorCode::PackageNotFound,
            'arrivePackage', 'finishReceiving', 'closeNotArrived', 'cancelShipment' => ErrorCode::ShipmentNotFound,
            'reportUnknownGoods', 'addPackage', 'closeDiscrepancy', 'reopen', 'cancelManualNotice'
                => ErrorCode::NoticeNotFound,
            'resolveUnknownGoods' => ErrorCode::UnknownGoodsNotFound,
            'correctReceipt' => ErrorCode::ReceiptNotFound,
            'startTransfer', 'reserve', 'releaseReservation', 'releaseAssignment', 'changeStatus',
            'recordDimensions'
                => ErrorCode::ItemNotFound,
            'cancelNoFitReport', 'resolveNoFit' => ErrorCode::ReportNotFound,
            'putAway', 'assignStandardLocation', 'startBlock', 'startUnblock', 'scrap' => ErrorCode::LocationNotFound,
            default => ErrorCode::TaskNotFound,
        };
    }

    private static function item(World $w): int
    {
        return $w->column("SELECT id FROM items WHERE item_number = 'P-1'")[0];
    }

    /**
     * @param list<string> $roles
     * @param callable(World): Call $prepare
     * @return array{method: string, roles: list<string>, prepare: callable(World): Call}
     */
    private static function entry(string $method, array $roles, callable $prepare): array
    {
        return ['method' => $method, 'roles' => $roles, 'prepare' => $prepare];
    }
}
