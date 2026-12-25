<?php

declare(strict_types=1);

namespace Tests\Support;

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

        return [
            'átvétel' => self::entry('receive', self::DOCK_ROLES, static function (World $w): Call {
                [$ownerId, $itemId] = $w->example();

                return $w->call(self::WORKER, 'receive', $ownerId, $itemId, 'R', 7, StockStatus::Available, true);
            }),
            'első betárolás' => self::entry('putAway', self::DOCK_ROLES, static function (World $w): Call {
                $ownerId = $w->owner('T1');
                $w->location('R', 'RECEIVING');
                $w->location('N', 'NEW_PART');
                $w->receive($ownerId, $w->item($ownerId, 'P-1'), 'R', 10);

                return $w->call(self::WORKER, 'putAway', 'R', 'P-1', 10, 'N');
            }),
            'betárolás a standard helyre' => self::entry('putAway', self::DOCK_ROLES, static function (World $w): Call {
                $w->example();

                return $w->call(self::WORKER, 'putAway', 'R', 'P-1', 10, 'A');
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

                return $w->call(self::WORKER, 'reportNoFit', 'R', 'P-1', 60);
            }),
            'jelzés visszavonása' => self::entry(
                'cancelNoFitReport',
                self::DOCK_ROLES,
                static function (World $w): Call {
                    $w->example();

                    return $w->call(self::WORKER, 'cancelNoFitReport', $w->reportNoFit());
                },
            ),
            'lehetetlen betárolás igazolása' => self::entry('resolveNoFit', [self::SHOOTER], static function (World $w): Call {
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

                    return $w->call(self::WORKER, 'pickUpTransfer', $taskId, 'A');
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
            'kivételes áthelyezés lemondása' => self::entry(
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
                    new ItemDimensions(400, 300, 200, 2500),
                ),
            ),
        ];
    }

    /** A nem látható rekord hibakódja: a művelet belépési adata szerint. */
    public static function notFoundCode(string $method): ErrorCode
    {
        return match ($method) {
            'create' => ErrorCode::OwnerNotFound,
            'receive', 'startTransfer', 'reserve', 'releaseReservation', 'releaseAssignment', 'changeStatus',
            'recordDimensions'
                => ErrorCode::ItemNotFound,
            'cancelNoFitReport', 'resolveNoFit' => ErrorCode::ReportNotFound,
            'putAway', 'assignStandardLocation', 'reportNoFit', 'startBlock', 'startUnblock', 'scrap' => ErrorCode::LocationNotFound,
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
