<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Inbound\NoticeRepository;
use App\Domain\Shared\DomainException;
use App\Domain\Shared\ErrorCode;
use App\Domain\Stock\OperationResult;
use App\Domain\Stock\Reference;
use App\Domain\Stock\ReservationLine;
use App\Domain\Stock\StockServices;
use App\Domain\Stock\StockStatus;
use App\Domain\User\Actor;
use App\Domain\User\Permission;
use PDO;

/** Egy integrációs teszt adatai és műveletei. A törzsadat közvetlenül, a készlet a szolgáltatáson át jön létre. */
final class World
{
    public readonly FakeModules $modules;
    public readonly StockServices $services;

    /** @var array<string, int> vonalkód → azonosító */
    public array $locations = [];

    /** @var array<string, Actor> */
    private array $actors = [];

    /** @var array<string, array<int, int>> kérésazonosító → cikk → előjeles rendelési foglalás */
    private array $orderReservations = [];

    /** @var list<Worker> */
    private array $workers = [];

    private int $users = 0;

    private ?Inbox $inbox = null;

    public function __construct(public readonly Environment $environment)
    {
        $this->modules = new FakeModules(new NoticeRepository($environment->app));
        $this->services = StockServices::create(
            $environment->app,
            $this->modules,
            $this->modules,
            $this->modules,
            $this->modules,
        );
    }

    // ---------------------------------------------------------------- Törzsadat

    public function owner(string $code): int
    {
        return $this->insert('INSERT INTO owners (code, name) VALUES (?, ?)', [$code, "{$code} Kitalált Kft."]);
    }

    /** @param bool $measured a méretek is kitöltöttek, így a cikknek standard hely jelölhető ki */
    public function item(int $ownerId, string $number, ?string $barcode = null, bool $measured = true): int
    {
        return $this->insert(
            'INSERT INTO items (owner_id, item_number, name, barcode, length_mm, width_mm, height_mm, weight_g)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$ownerId, $number, 'Próbacikk', $barcode, ...($measured ? [300, 200, 100, 1500] : [null, null, null, null])],
        );
    }

    public function location(string $barcode, string $type = 'STORAGE', string $status = 'ACTIVE'): int
    {
        return $this->locations[$barcode] = $this->insert(
            'INSERT INTO locations (barcode, type, status) VALUES (?, ?, ?)',
            [$barcode, $type, $status],
        );
    }

    /** A tárhelykezelő és a leltármodul még hiányzik, ezért az állapotot a teszt közvetlenül állítja. */
    public function setLocationStatus(string $barcode, string $status): void
    {
        $this->sql('UPDATE locations SET status = ? WHERE barcode = ?', [$status, $barcode]);
    }

    public function setItemStatus(int $itemId, string $status): void
    {
        $this->sql('UPDATE items SET status = ? WHERE id = ?', [$status, $itemId]);
    }

    // ---------------------------------------------------------------- Felhasználók

    /**
     * Szerepkör az adatbázisban tárolt jogaival. Az order a még hiányzó automatikus
     * rendelésfeldolgozást helyettesíti: a foglalás joga szerepkörhöz nem rendelhető.
     */
    public function actor(string $role): Actor
    {
        return $this->actors[$role] ??= match ($role) {
            'order' => new Actor($this->userId(), [Permission::StockReserve, Permission::StockViewAll]),
            default => new Actor($this->userId(), array_map(
                Permission::from(...),
                $this->column(
                    'SELECT p.code FROM permissions p JOIN role_permissions rp ON rp.permission_id = p.id
                     JOIN roles r ON r.id = rp.role_id WHERE r.code = ?',
                    [$role],
                ),
            )),
        };
    }

    /** Minden műveleti jog, de csak a felsorolt tulajdonosokra. */
    public function actorLimitedTo(int ...$ownerIds): Actor
    {
        return new Actor(
            $this->userId(),
            array_values(array_filter(
                Permission::cases(),
                static fn (Permission $p): bool => !in_array($p, [Permission::StockViewAll, Permission::ItemManageAll], true),
            )),
            array_values($ownerIds),
        );
    }

    public function userId(): int
    {
        $name = 'user' . ++$this->users;

        return $this->insert(
            'INSERT INTO users (username, display_name, password_hash) VALUES (?, ?, ?)',
            [$name, $name, '!'],
        );
    }

    // ---------------------------------------------------------------- Műveletek

    public function call(string $role, string $method, mixed ...$arguments): Call
    {
        $isItemService = in_array($method, Operations::ITEM_METHODS, true);

        return new Call($this->actor($role), $method, $arguments, $isItemService ? null : Call::newRequestId());
    }

    public function run(Call $call): mixed
    {
        $result = $call->run($this->services);
        $this->record($call);

        return $result;
    }

    public function do(string $role, string $method, mixed ...$arguments): mixed
    {
        return $this->run($this->call($role, $method, ...$arguments));
    }

    /** Sikeres rendelési foglalás feljegyzése az egyeztetéshez; ismételt kérés egyszer számít. */
    public function record(Call $call): void
    {
        if (!in_array($call->method, ['reserve', 'releaseReservation'], true)) {
            return;
        }
        $sums = [];
        foreach ($call->arguments[2] as $line) {
            $sums[$line->itemId] = ($sums[$line->itemId] ?? 0)
                + ($call->method === 'reserve' ? $line->quantity : -$line->quantity);
        }
        $this->orderReservations[$call->requestId->value] = $sums;
    }

    /** Elutasított művelet, amely az adatbázisban semmit nem változtat. */
    public function refused(ErrorCode $code, Call $call): DomainException
    {
        $before = $this->snapshot();
        $e = Assert::fails($code, fn (): mixed => $this->run($call));
        $this->assertUnchanged($before, "Az elutasított {$call->method} változást hagyott");

        return $e;
    }

    public function receive(
        int $ownerId,
        int $itemId,
        string $location,
        int $quantity,
        StockStatus $status = StockStatus::Available,
        bool $advised = true,
    ): OperationResult {
        return $this->do('warehouse_worker', 'receive', $ownerId, $itemId, $location, $quantity, $status, $advised);
    }

    public function reserveCall(int $ownerId, int $itemId, int $quantity): Call
    {
        return $this->call('order', 'reserve', $ownerId, new Reference('ORDER', 1), [
            new ReservationLine($itemId, $quantity),
        ]);
    }

    public function releaseCall(int $ownerId, int $itemId, int $quantity): Call
    {
        return $this->call('order', 'releaseReservation', $ownerId, new Reference('ORDER', 1), [
            new ReservationLine($itemId, $quantity),
        ]);
    }

    /** Átvett áru a megadott NEW_PART helyen; a hely szükség szerint létrejön. */
    public function atNewPart(int $ownerId, int $itemId, string $location, int $quantity): void
    {
        $dock = "DOCK-{$ownerId}";
        isset($this->locations[$dock]) || $this->location($dock, 'RECEIVING');
        isset($this->locations[$location]) || $this->location($location, 'NEW_PART');
        $this->receive($ownerId, $itemId, $dock, $quantity);
        $number = $this->column('SELECT item_number FROM items WHERE id = ?', [$itemId])[0];
        $this->do('warehouse_worker', 'putAway', $dock, $number, $quantity, $location);
    }

    public function assignCall(string $from, string $number, string $target): Call
    {
        return $this->call('trouble_shooter', 'assignStandardLocation', $from, $number, $target);
    }

    /** Átvett cikk a frissen kijelölt standard helyén; a hely szükség szerint létrejön. */
    public function stocked(int $ownerId, string $number, string $location, int $quantity, int $reserved = 0): int
    {
        $itemId = $this->item($ownerId, $number);
        isset($this->locations[$location]) || $this->location($location);
        $this->atNewPart($ownerId, $itemId, "NEW-{$ownerId}", $quantity);
        $this->run($this->assignCall("NEW-{$ownerId}", $number, $location));
        if ($reserved > 0) {
            $this->run($this->reserveCall($ownerId, $itemId, $reserved));
        }

        return $itemId;
    }

    /**
     * A specifikáció 3.3 példája: A 40/30, R 60 darab, B szabad.
     *
     * @return array{int, int} tulajdonos, cikk
     */
    public function example(): array
    {
        $ownerId = $this->owner('T1');
        foreach (['R' => 'RECEIVING', 'A' => 'STORAGE', 'B' => 'STORAGE', 'C' => 'STORAGE', 'Z' => 'BLOCKED'] as $code => $type) {
            $this->location($code, $type);
        }
        $itemId = $this->stocked($ownerId, 'P-1', 'A', 40, 30);
        $this->receive($ownerId, $itemId, 'R', 60);

        return [$ownerId, $itemId];
    }

    public function reportNoFit(): int
    {
        return $this->do('warehouse_worker', 'reportNoFit', 'R', 'P-1', 60)->reportId;
    }

    /** Az example() után: AC-12 állapota. @return int a feladat */
    public function resolveNoFit(): int
    {
        return $this->do('trouble_shooter', 'resolveNoFit', $this->reportNoFit(), 'B')->taskId;
    }

    public function pickUp(int $taskId, string $source = 'A'): void
    {
        $this->do('warehouse_worker', 'pickUpTransfer', $taskId, $source);
    }

    // ---------------------------------------------------------------- Lekérdezés

    /** @return list<int>|null mennyiség és foglalt mennyiség; NULL, ha nincs készletsor */
    public function stock(int $itemId, string $location, string $status = 'AVAILABLE'): ?array
    {
        $rows = $this->rows(
            'SELECT s.quantity, s.reserved_quantity FROM stock s JOIN locations l ON l.id = s.location_id
             WHERE s.item_id = ? AND l.barcode = ? AND s.stock_status = ?',
            [$itemId, $location, $status],
        );

        return $rows === [] ? null : array_values($rows[0]);
    }

    public function assignedTo(int $itemId): ?string
    {
        return $this->column(
            'SELECT l.barcode FROM location_assignments a JOIN locations l ON l.id = a.location_id WHERE a.item_id = ?',
            [$itemId],
        )[0] ?? null;
    }

    public function ownerOf(string $location): ?int
    {
        return $this->column('SELECT owner_id FROM locations WHERE barcode = ?', [$location])[0];
    }

    /** @return array<string, mixed> */
    public function task(int $id): array
    {
        return $this->rows('SELECT * FROM transfer_tasks WHERE id = ?', [$id])[0];
    }

    public function reportStatus(int $id): string
    {
        return $this->column('SELECT status FROM no_fit_reports WHERE id = ?', [$id])[0];
    }

    /** A művelet naplósorai: [tárhely, állapot, előjeles mennyiség]. @return list<list<mixed>> */
    public function movements(int $operationId): array
    {
        return array_map(array_values(...), $this->rows(
            'SELECT l.barcode, m.stock_status, m.quantity FROM stock_movements m
             JOIN locations l ON l.id = m.location_id WHERE m.operation_id = ? ORDER BY m.quantity',
            [$operationId],
        ));
    }

    public function count(string $table, string $where = '1 = 1'): int
    {
        return $this->column("SELECT COUNT(*) FROM {$table} WHERE {$where}")[0];
    }

    /** @param list<mixed> $parameters */
    public function sql(string $sql, array $parameters = []): void
    {
        $this->environment->admin->prepare($sql)->execute($parameters);
    }

    /** @param list<mixed> $parameters @return list<array<string, mixed>> */
    public function rows(string $sql, array $parameters = []): array
    {
        $statement = $this->environment->admin->prepare($sql);
        $statement->execute($parameters);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param list<mixed> $parameters @return list<mixed> */
    public function column(string $sql, array $parameters = []): array
    {
        return array_map(static fn (array $row): mixed => array_values($row)[0], $this->rows($sql, $parameters));
    }

    /** Minden adattábla teljes, véglegesített tartalma. @return array<string, list<array<string, mixed>>> */
    public function snapshot(): array
    {
        $snapshot = [];
        foreach (Environment::DATA_TABLES as $table) {
            $snapshot[$table] = $this->rows("SELECT * FROM {$table} ORDER BY 1, 2");
        }

        return $snapshot;
    }

    /** @param array<string, list<array<string, mixed>>> $before */
    public function assertUnchanged(array $before, string $message): void
    {
        foreach ($this->snapshot() as $table => $rows) {
            Assert::same($before[$table], $rows, "{$message} ({$table})");
        }
        Assert::true(!$this->environment->app->inTransaction(), "{$message}: nyitva maradt a tranzakció.");
    }

    // ---------------------------------------------------------------- Párhuzamos folyamatok

    /** @param string|null $pauseAfter az első olyan utasítás után megáll, amely ezt a szövegrészt tartalmazza */
    public function worker(Call|ImportCall $call, ?string $pauseAfter = null, bool $failAfterPause = false): Worker
    {
        return $this->workers[] = Worker::start(
            ['call' => $call, 'pauseAfter' => $pauseAfter, 'fail' => $failAfterPause],
        );
    }

    /**
     * Az első művelet a megadott pontig fut, és ott a zárjaival együtt megáll. A második csak akkor
     * indul, és az első csak akkor folytatja, amikor a második már bizonyítottan zárra vár.
     *
     * @return array{Outcome, Outcome}
     */
    public function race(
        Call|ImportCall $first,
        Call|ImportCall $second,
        string $pauseAfter = '',
        bool $firstFails = false,
    ): array {
        // Alapesetben a művelet utolsó utasítása után, közvetlenül a véglegesítés előtt áll meg.
        $pauseAfter = $pauseAfter !== '' ? $pauseAfter
            : ($first instanceof ImportCall ? 'INSERT INTO inbound_lines'
            : ($first->requestId === null ? 'INSERT INTO audit_log' : 'UPDATE processed_requests'));
        $winner = $this->worker($first, $pauseAfter, $firstFails);
        $winner->go();
        $winner->waitUntilPaused();
        $follower = $this->worker($second);
        $follower->go();
        $follower->waitUntilBlocked($this->environment->control);
        $winner->go();
        $outcomes = [$winner->outcome(), $follower->outcome()];
        foreach ([$first, $second] as $index => $call) {
            if ($call instanceof Call && $outcomes[$index]->error === null) {
                $this->record($call);
            }
        }

        return $outcomes;
    }

    /** A beérkeztetés ideiglenes mappái és csatornái; a teszt végén törlődnek. */
    public function inbox(): Inbox
    {
        return $this->inbox ??= new Inbox($this);
    }

    /** A külön folyamatok leállítása és az ideiglenes mappák törlése. */
    public function close(): void
    {
        $this->stopWorkers();
        $this->inbox?->remove();
    }

    public function stopWorkers(): void
    {
        foreach ($this->workers as $worker) {
            $worker->stop();
        }
        $this->workers = [];
    }

    // ---------------------------------------------------------------- Invariánsok

    public function assertInvariants(): void
    {
        $empty = fn (string $rule, string $sql): null => Assert::same([], $this->rows($sql), "Sérült invariáns: {$rule}");

        // A docs/adatbazis.md két egyeztető lekérdezése.
        $empty('a készlet egyenlő a mozgások összegével', <<<'SQL'
            SELECT owner_id, item_id, location_id, hu_key, stock_status, SUM(quantity) AS difference
            FROM (
                SELECT owner_id, item_id, location_id, hu_key, stock_status, quantity FROM stock
                UNION ALL
                SELECT owner_id, item_id, location_id, COALESCE(handling_unit_id, 0), stock_status, -quantity
                FROM stock_movements
            ) AS u
            GROUP BY owner_id, item_id, location_id, hu_key, stock_status
            HAVING difference <> 0
            SQL);
        $empty('standard helyen csak az oda rendelt cikk áll', <<<'SQL'
            SELECT s.id FROM stock s
            LEFT JOIN location_assignments a
                   ON a.owner_id = s.owner_id AND a.item_id = s.item_id AND a.location_id = s.location_id
            WHERE s.location_type = 'STORAGE' AND a.id IS NULL
            SQL);
        $empty(
            '0 ≤ foglalt ≤ mennyiség',
            'SELECT * FROM stock WHERE quantity < 0 OR reserved_quantity < 0 OR reserved_quantity > quantity',
        );
        $empty('a tárhely tulajdonosa pontosan akkor kitöltött, ha készlet vagy összerendelés köti', <<<'SQL'
            SELECT l.barcode, l.owner_id, b.owner_id AS bound_to FROM locations l
            LEFT JOIN (SELECT location_id, owner_id FROM stock UNION SELECT location_id, owner_id FROM location_assignments) b
                   ON b.location_id = l.id
            WHERE NOT (l.owner_id <=> b.owner_id)
            SQL);
        $empty('a két helyet érintő művelet két sor, az egy helyet érintő egy', <<<'SQL'
            SELECT o.id, o.movement_type, COUNT(m.id) AS line_count FROM stock_operations o
            LEFT JOIN stock_movements m ON m.operation_id = o.id GROUP BY o.id, o.movement_type
            HAVING line_count <> IF(o.movement_type IN ('RECEIPT', 'SCRAP'), 1, 2)
            SQL);
        $empty('nyitott teljes áthelyezés mennyisége a forráshely teljes készlete', <<<'SQL'
            SELECT t.id FROM transfer_tasks t
            LEFT JOIN stock s ON s.item_id = t.item_id AND s.location_id = t.source_location_id
            WHERE t.task_type = 'FULL' AND t.status IN ('PENDING', 'IN_PROGRESS') AND NOT (s.quantity <=> t.quantity)
            SQL);
        $empty('NEW_PART készlet csak szabad vagy zárolásra lefoglalt AVAILABLE lehet', <<<'SQL'
            SELECT id FROM stock WHERE location_type = 'NEW_PART' AND (stock_status <> 'AVAILABLE' OR quantity = 0)
            SQL);
        $empty('minden véglegesített kérésnek van eredménye', 'SELECT id FROM processed_requests WHERE response IS NULL');
        $this->assertReservations();
    }

    /** Foglalt mennyiség = rendelési foglalások + nyitott zárolási és feloldási feladatok; rendelésre csak standard helyen. */
    private function assertReservations(): void
    {
        $expected = [];
        foreach ($this->orderReservations as $sums) {
            foreach ($sums as $itemId => $quantity) {
                $expected[$itemId] = ($expected[$itemId] ?? 0) + $quantity;
            }
        }
        $actual = [];
        $rows = $this->rows(<<<'SQL'
            SELECT s.item_id, s.location_type, s.reserved_quantity - COALESCE((
                       SELECT SUM(t.quantity) FROM transfer_tasks t
                       WHERE t.item_id = s.item_id AND t.source_location_id = s.location_id
                         AND t.source_stock_status = s.stock_status
                         AND t.task_type IN ('BLOCK', 'UNBLOCK') AND t.status IN ('PENDING', 'IN_PROGRESS')
                   ), 0) AS ordered
            FROM stock s
            SQL);
        foreach ($rows as $row) {
            $ordered = (int) $row['ordered'];
            if ($row['location_type'] !== 'STORAGE') {
                Assert::same(0, $ordered, 'Sérült invariáns: rendelési foglalás nem standard helyen');
            }
            $actual[$row['item_id']] = ($actual[$row['item_id']] ?? 0) + $ordered;
        }
        $expected = array_filter($expected);
        $actual = array_filter($actual);
        ksort($expected);
        ksort($actual);
        Assert::same($expected, $actual, 'Sérült invariáns: a foglalások nem egyeznek (cikk → rendelésre foglalt)');
    }

    /** @param list<mixed> $parameters */
    private function insert(string $sql, array $parameters): int
    {
        $this->sql($sql, $parameters);

        return (int) $this->environment->admin->lastInsertId();
    }
}
