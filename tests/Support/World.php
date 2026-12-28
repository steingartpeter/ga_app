<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Inbound\InboundResult;
use App\Domain\Inbound\NoticeStatus;
use App\Domain\Shared\DomainException;
use App\Domain\Shared\ErrorCode;
use App\Domain\Stock\OperationResult;
use App\Domain\Stock\Reference;
use App\Domain\Stock\ReservationLine;
use App\Domain\Stock\StockStatus;
use App\Domain\User\Actor;
use App\Domain\User\Permission;
use PDO;

/** Egy integrációs teszt adatai és műveletei. A törzsadat közvetlenül, a készlet a szolgáltatáson át jön létre. */
final class World
{
    public readonly FakeModules $modules;
    public readonly Services $services;

    /** @var array<string, int> vonalkód → azonosító */
    public array $locations = [];

    /** @var array<string, Actor> */
    private array $actors = [];

    /** @var array<string, array<int, int>> kérésazonosító → cikk → előjeles rendelési foglalás */
    private array $orderReservations = [];

    /** @var list<Worker> */
    private array $workers = [];

    private int $users = 0;

    private int $packages = 0;

    /** Az example() kipakolásra váró kollija. */
    public private(set) int $openPackage = 0;

    private ?Inbox $inbox = null;

    private ?WebApp $web = null;

    public function __construct(public readonly Environment $environment)
    {
        $this->services = new Services($environment->app);
        $this->modules = $this->services->modules;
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
            default => $this->actorOf($role),
        };
    }

    /** Szerepkör a megadott hozzárendelt tulajdonosokkal. */
    public function actorOf(string $role, int ...$ownerIds): Actor
    {
        return new Actor($this->userId(), array_map(
            Permission::from(...),
            $this->column(
                'SELECT p.code FROM permissions p JOIN role_permissions rp ON rp.permission_id = p.id
                 JOIN roles r ON r.id = rp.role_id WHERE r.code = ?',
                [$role],
            ),
        ), array_values($ownerIds));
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
        $requestId = Services::takesRequestId($method) ? Call::newRequestId() : null;

        return new Call($this->actor($role), $method, $arguments, $requestId);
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

    /** Az átvételi zóna, ahol a tesztek kollijai állnak; az első használatkor jön létre. */
    public function zone(): string
    {
        isset($this->locations['ZONA']) || $this->location('ZONA', 'RECEIVING');

        return 'ZONA';
    }

    public function arriveCall(int $shipmentId, string $packageNumber): Call
    {
        return $this->call('warehouse_worker', 'arrivePackage', $shipmentId, $packageNumber, $this->zone());
    }

    public function arrive(int $shipmentId, string $packageNumber): InboundResult
    {
        return $this->run($this->arriveCall($shipmentId, $packageNumber));
    }

    /** Minden kipakolásra váró kolli készre jelentése, majd „Átvétel kész”. */
    public function finishShipment(int $shipmentId): InboundResult
    {
        $waiting = $this->column(
            "SELECT p.id FROM inbound_packages p JOIN inbound_notices n ON n.id = p.notice_id
             WHERE n.shipment_id = ? AND n.status = 'RECEIVING' AND p.status = 'ARRIVED' ORDER BY p.id",
            [$shipmentId],
        );
        foreach ($waiting as $packageId) {
            $this->do('warehouse_worker', 'finishPackage', $packageId);
        }

        return $this->do('warehouse_worker', 'finishReceiving', $shipmentId);
    }

    /** Betárolás egy saját, a végére valódi műveletekkel lezárt avizó kollijából, közvetlenül a megadott célhelyre. */
    public function receive(
        int $ownerId,
        int $itemId,
        string $location,
        int $quantity,
        StockStatus $status = StockStatus::Available,
        bool $advised = true,
    ): OperationResult {
        $call = $this->receiveCall($ownerId, $itemId, $location, $quantity, $status, $advised);
        $result = $this->run($call);
        [$notice] = $this->rows(
            'SELECT n.id, n.shipment_id FROM inbound_notices n JOIN inbound_packages p ON p.notice_id = n.id WHERE p.id = ?',
            [$call->arguments[0]],
        );
        $finished = $this->finishShipment($notice['shipment_id']);
        if ($finished->notices[$notice['id']] === NoticeStatus::Discrepancy) {
            $this->do('trouble_shooter', 'closeDiscrepancy', $notice['id'], 'Rendben');
        }

        return $result;
    }

    /** Betárolás egy most létrejött, átvett kolliból; a kolli és az avizó nyitva marad. */
    public function receiveCall(
        int $ownerId,
        int $itemId,
        string $location,
        int $quantity,
        StockStatus $status = StockStatus::Available,
        bool $advised = true,
    ): Call {
        return $this->call(
            'warehouse_worker',
            'receive',
            $this->package($ownerId, [[$itemId, $advised ? $quantity : 0]]),
            $this->itemNumber($itemId),
            $location,
            $quantity,
            $status,
        );
    }

    /**
     * Egykollis szállítmány fájl nélkül. Ha átvett, az avizó RECEIVING.
     *
     * @param list<array{int, int}> $lines cikk és várt mennyiség; 0: nem avizált tétel
     * @return int a kolli
     */
    public function package(int $ownerId, array $lines, bool $arrived = true): int
    {
        $number = 'SZ-' . ++$this->packages;
        $userId = $this->actor('warehouse_worker')->userId;
        $shipmentId = $this->insert(
            "INSERT INTO inbound_shipments (source, shipment_number, created_by) VALUES ('MANUAL', ?, ?)",
            [$number, $userId],
        );
        $noticeId = $this->insert(
            'INSERT INTO inbound_notices (shipment_id, shipment_number, owner_id, status) VALUES (?, ?, ?, ?)',
            [$shipmentId, $number, $ownerId, $arrived ? 'RECEIVING' : 'ANNOUNCED'],
        );
        $invoiceId = $this->insert(
            'INSERT INTO inbound_invoices (notice_id, owner_id, invoice_number) VALUES (?, ?, ?)',
            [$noticeId, $ownerId, "SZLA-{$this->packages}"],
        );
        $packageId = $this->insert(
            "INSERT INTO inbound_packages (notice_id, owner_id, invoice_id, package_number, sequence_number, origin,
                 status, arrived_by, zone_location_id, arrived_at)
             VALUES (?, ?, ?, ?, 1, 'ADVISED', ?, ?, ?, " . ($arrived ? 'UTC_TIMESTAMP(3)' : 'NULL') . ')',
            [
                $noticeId, $ownerId, $invoiceId, "K-{$this->packages}", $arrived ? 'ARRIVED' : 'EXPECTED',
                $arrived ? $userId : null, $arrived ? $this->locations[$this->zone()] : null,
            ],
        );
        foreach ($lines as $index => [$itemId, $expected]) {
            $this->sql(
                'INSERT INTO inbound_lines (package_id, owner_id, item_id, origin, purchase_order_number,
                     purchase_order_line, expected_quantity, value_amount, value_currency)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $packageId, $ownerId, $itemId,
                    ...($expected > 0
                        ? ['ADVISED', '4500000001', sprintf('%06d', 10 * ($index + 1)), $expected, '12.50', 'EUR']
                        : ['UNADVISED', null, null, 0, null, null]),
                ],
            );
        }

        return $packageId;
    }

    public function noticeOf(int $packageId): int
    {
        return $this->column('SELECT notice_id FROM inbound_packages WHERE id = ?', [$packageId])[0];
    }

    public function shipmentOf(int $packageId): int
    {
        return $this->column(
            'SELECT n.shipment_id FROM inbound_packages p JOIN inbound_notices n ON n.id = p.notice_id WHERE p.id = ?',
            [$packageId],
        )[0];
    }

    public function noticeStatus(int $noticeId): string
    {
        return $this->column('SELECT status FROM inbound_notices WHERE id = ?', [$noticeId])[0];
    }

    /** @return list<int> a kolli tételeinek átvett mennyisége a fájl sorrendjében */
    public function received(int $packageId): array
    {
        return $this->column('SELECT received_quantity FROM inbound_lines WHERE package_id = ? ORDER BY id', [$packageId]);
    }

    public function itemNumber(int $itemId): string
    {
        return $this->column('SELECT item_number FROM items WHERE id = ?', [$itemId])[0];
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

    /** Új cikk áruja a megadott NEW_PART helyen; a hely szükség szerint létrejön. */
    public function atNewPart(int $ownerId, int $itemId, string $location, int $quantity): void
    {
        isset($this->locations[$location]) || $this->location($location, 'NEW_PART');
        $this->receive($ownerId, $itemId, $location, $quantity);
    }

    public function assignCall(string $from, string $number, string $target): Call
    {
        return $this->call('trouble_shooter', 'assignStandardLocation', $from, $number, $target);
    }

    /** Betárolt cikk a frissen kijelölt standard helyén; a hely szükség szerint létrejön. */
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
     * A specifikáció 3.3 példája: A 40/30, a kipakolásra váró kolliban 60 darab, B szabad.
     *
     * @return array{int, int} tulajdonos, cikk
     */
    public function example(): array
    {
        $ownerId = $this->owner('T1');
        foreach (['A' => 'STORAGE', 'B' => 'STORAGE', 'C' => 'STORAGE', 'Z' => 'BLOCKED'] as $code => $type) {
            $this->location($code, $type);
        }
        $itemId = $this->stocked($ownerId, 'P-1', 'A', 40, 30);
        $this->openPackage = $this->package($ownerId, [[$itemId, 60]]);

        return [$ownerId, $itemId];
    }

    /** Betárolás az example() kollijából. */
    public function unpackCall(int $quantity, string $target = 'A', StockStatus $status = StockStatus::Available): Call
    {
        return $this->call('warehouse_worker', 'receive', $this->openPackage, 'P-1', $target, $quantity, $status);
    }

    /** @param int $unpacked ennyi darab fért el a standard helyen; a jelzés a kolliban maradó többiről szól */
    public function reportNoFit(int $unpacked = 0): int
    {
        if ($unpacked > 0) {
            $this->run($this->unpackCall($unpacked));
        }

        return $this->do('warehouse_worker', 'reportNoFit', $this->openPackage, 'P-1', 60 - $unpacked)->reportId;
    }

    /** Az example() után a jelzés rendezése a B hellyel; 20 betárolt darabbal az AC-12 állapota. @return int a feladat */
    public function resolveNoFit(int $unpacked = 0): int
    {
        return $this->do('trouble_shooter', 'resolveNoFit', $this->reportNoFit($unpacked), 'B')->taskId;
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

    public function ownerId(string $code): int
    {
        return $this->column('SELECT id FROM owners WHERE code = ?', [$code])[0];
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
    public function worker(Call|DatabaseCall $call, ?string $pauseAfter = null, bool $failAfterPause = false): Worker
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
        Call|DatabaseCall $first,
        Call|DatabaseCall $second,
        string $pauseAfter = '',
        bool $firstFails = false,
    ): array {
        // Alapesetben a művelet utolsó utasítása után, közvetlenül a véglegesítés előtt áll meg.
        $pauseAfter = $pauseAfter !== '' ? $pauseAfter
            : ($first instanceof ImportCall ? 'INSERT INTO inbound_lines'
            : (!$first instanceof Call || $first->requestId === null ? 'INSERT INTO audit_log' : 'UPDATE processed_requests'));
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

    /** A webalkalmazás kiszolgáló nélkül, léptethető órával és saját ideiglenes tárolóval. */
    public function web(): WebApp
    {
        return $this->web ??= new WebApp($this);
    }

    /** A külön folyamatok leállítása és az ideiglenes mappák törlése. */
    public function close(): void
    {
        $this->stopWorkers();
        $this->inbox?->remove();
        $this->web?->remove();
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
            SELECT o.id, COALESCE(r.movement_type, o.movement_type) AS booked_type, COUNT(m.id) AS line_count
            FROM stock_operations o
            LEFT JOIN stock_operations r ON r.id = o.reverses_operation_id
            LEFT JOIN stock_movements m ON m.operation_id = o.id GROUP BY o.id, booked_type
            HAVING line_count <> IF(booked_type IN ('RECEIPT', 'SCRAP'), 1, 2)
            SQL);
        $empty('nyitott teljes áthelyezés mennyisége a forráshely teljes készlete', <<<'SQL'
            SELECT t.id FROM transfer_tasks t
            LEFT JOIN stock s ON s.item_id = t.item_id AND s.location_id = t.source_location_id
            WHERE t.task_type = 'FULL' AND t.status IN ('PENDING', 'IN_PROGRESS') AND NOT (s.quantity <=> t.quantity)
            SQL);
        $empty('NEW_PART készlet csak szabad vagy zárolásra lefoglalt AVAILABLE lehet', <<<'SQL'
            SELECT id FROM stock WHERE location_type = 'NEW_PART' AND (stock_status <> 'AVAILABLE' OR quantity = 0)
            SQL);
        $empty('új cikk és zárolt helyen egyszerre egy cikk áll, a nyitott feladatok áruját is számolva', <<<'SQL'
            SELECT l.barcode FROM locations l JOIN (
                SELECT location_id, item_id FROM stock WHERE quantity > 0
                UNION SELECT source_location_id, item_id FROM transfer_tasks WHERE status IN ('PENDING', 'IN_PROGRESS')
                UNION SELECT target_location_id, item_id FROM transfer_tasks WHERE status IN ('PENDING', 'IN_PROGRESS')
            ) u ON u.location_id = l.id
            WHERE l.type IN ('NEW_PART', 'BLOCKED') GROUP BY l.id, l.barcode HAVING COUNT(DISTINCT u.item_id) > 1
            SQL);
        $empty('az átvételi zóna készletmentes, és tulajdonosa sincs', <<<'SQL'
            SELECT l.id FROM locations l WHERE l.type = 'RECEIVING' AND (
                l.owner_id IS NOT NULL OR EXISTS (SELECT 1 FROM stock_movements m WHERE m.location_id = l.id)
            )
            SQL);
        $empty('minden véglegesített kérésnek van eredménye', 'SELECT id FROM processed_requests WHERE response IS NULL');
        $this->assertInbound($empty);
        $this->assertReservations();
    }

    /** A docs/spec-02-beerkeztetes.md 5. szakaszának egyeztetése, és a 4. szakasz állapotainak összefüggései. */
    private function assertInbound(callable $empty): void
    {
        $empty('a tétel átvett mennyisége az érvényes és leltárra váró átvételekből rá osztott darabok összege', <<<'SQL'
            SELECT l.id FROM inbound_lines l
            LEFT JOIN inbound_receipt_lines rl ON rl.line_id = l.id
            LEFT JOIN inbound_receipts r ON r.id = rl.receipt_id AND r.status IN ('VALID', 'COUNT_REQUESTED')
            LEFT JOIN stock_movements m ON m.operation_id = r.stock_operation_id
            GROUP BY l.id, l.received_quantity, l.damaged_quantity, l.on_hold_quantity
            HAVING l.received_quantity <> COALESCE(SUM(IF(r.id IS NULL, 0, rl.quantity)), 0)
                OR l.damaged_quantity <> COALESCE(SUM(IF(m.stock_status = 'DAMAGED', rl.quantity, 0)), 0)
                OR l.on_hold_quantity <> COALESCE(SUM(IF(m.stock_status = 'ON_HOLD', rl.quantity, 0)), 0)
            SQL);
        $empty('az átvétel mennyisége az elosztásának összege', <<<'SQL'
            SELECT r.id FROM inbound_receipts r LEFT JOIN inbound_receipt_lines rl ON rl.receipt_id = r.id
            GROUP BY r.id, r.quantity HAVING NOT (r.quantity <=> SUM(rl.quantity))
            SQL);
        $empty('kollinként és cikkenként az átvett mennyiség a kollira hivatkozó mozgások összege', <<<'SQL'
            SELECT package_id, item_id, SUM(quantity) AS difference FROM (
                SELECT package_id, item_id, received_quantity AS quantity FROM inbound_lines
                UNION ALL
                SELECT o.reference_id, m.item_id, -m.quantity FROM stock_operations o
                JOIN stock_movements m ON m.operation_id = o.id WHERE o.reference_type = 'INBOUND_PACKAGE'
            ) u GROUP BY package_id, item_id HAVING difference <> 0
            SQL);
        $empty('kollinként és cikkenként a leltárra váró mennyiség az átvételek eltérése', <<<'SQL'
            SELECT package_id, item_id, SUM(quantity) AS difference FROM (
                SELECT package_id, item_id, count_pending_quantity AS quantity FROM inbound_lines
                UNION ALL
                SELECT package_id, item_id, reported_quantity - quantity FROM inbound_receipts
                WHERE status = 'COUNT_REQUESTED'
            ) u GROUP BY package_id, item_id HAVING difference <> 0
            SQL);
        $empty('minden RECEIPT művelethez pontosan egy átvétel tartozik', <<<'SQL'
            SELECT o.id FROM stock_operations o LEFT JOIN inbound_receipts r ON r.stock_operation_id = o.id
            WHERE o.movement_type = 'RECEIPT' AND r.id IS NULL
            SQL);
        $empty('leltárra váró átvételhez egy RECEIPT_ERROR leltárkérés tartozik, máshoz nem', <<<'SQL'
            SELECT r.id FROM inbound_receipts r LEFT JOIN count_requests c ON c.inbound_receipt_id = r.id
            GROUP BY r.id, r.status HAVING COUNT(c.id) <> (r.status = 'COUNT_REQUESTED')
            SQL);
        $empty('lezárt avizóról pontosan egy visszajelzés készül, másról egy sem', <<<'SQL'
            SELECT n.id FROM inbound_notices n
            LEFT JOIN outbox_messages o ON o.message_type = 'RECEIPT_FEEDBACK' AND o.reference_id = n.id
                AND o.owner_id = n.owner_id
            GROUP BY n.id, n.status HAVING COUNT(o.id) <> (n.status = 'CLOSED')
            SQL);
        $empty('megjegyzés nélkül csak egyező avizó zárul le', <<<'SQL'
            SELECT n.id FROM inbound_notices n JOIN inbound_packages p ON p.notice_id = n.id
            LEFT JOIN inbound_lines l ON l.package_id = p.id
            WHERE n.status = 'CLOSED' AND n.closing_note IS NULL
            GROUP BY n.id, p.id
            HAVING MAX(p.status) = 'EXPECTED' OR (MAX(p.status) = 'ARRIVED' AND MAX(p.zone_location_id) IS NOT NULL)
                OR COALESCE(SUM(l.received_quantity), 0) = 0
                OR SUM(l.origin = 'UNADVISED' OR l.received_quantity <> l.expected_quantity
                       OR l.damaged_quantity + l.on_hold_quantity + l.count_pending_quantity > 0) > 0
            SQL);
        $empty('érvényes átvétel csak átvett kollin van', <<<'SQL'
            SELECT r.id FROM inbound_receipts r JOIN inbound_packages p ON p.id = r.package_id
            WHERE r.status <> 'REVERSED' AND p.status = 'EXPECTED'
            SQL);
        $empty('meg nem kezdett avizónak nincs átvett kollija', <<<'SQL'
            SELECT p.id FROM inbound_packages p JOIN inbound_notices n ON n.id = p.notice_id
            WHERE n.status = 'ANNOUNCED' AND p.status <> 'EXPECTED'
            SQL);
        // Az átállás előtt átvett kollinak nincs zónája, és a befejezett avizóján is ARRIVED maradt.
        $empty('befejezett átvételnek nincs kipakolásra váró kollija', <<<'SQL'
            SELECT p.id FROM inbound_packages p JOIN inbound_notices n ON n.id = p.notice_id
            WHERE n.status IN ('CLOSED', 'DISCREPANCY') AND p.status = 'ARRIVED' AND p.zone_location_id IS NOT NULL
            SQL);
        $empty('nyitott jelzés vagy abból indult nyitott áthelyezés kollija még kipakolásra vár', <<<'SQL'
            SELECT r.id FROM no_fit_reports r JOIN inbound_packages p ON p.id = r.package_id
            JOIN inbound_notices n ON n.id = p.notice_id
            LEFT JOIN transfer_tasks t ON t.no_fit_report_id = r.id AND t.status IN ('PENDING', 'IN_PROGRESS')
            WHERE (r.status = 'OPEN' OR t.id IS NOT NULL) AND (p.status <> 'ARRIVED' OR n.status <> 'RECEIVING')
            SQL);
        $empty('meg nem kezdett avizón nincs átvett darab és nyitott ismeretlenáru-jelzés', <<<'SQL'
            SELECT n.id FROM inbound_notices n
            WHERE n.status = 'ANNOUNCED' AND (
                EXISTS (SELECT 1 FROM inbound_packages p JOIN inbound_lines l ON l.package_id = p.id
                        WHERE p.notice_id = n.id AND l.received_quantity > 0)
                OR EXISTS (SELECT 1 FROM inbound_unknown_goods g WHERE g.notice_id = n.id AND g.status = 'OPEN')
            )
            SQL);
        $empty('egy cikk egy kolliban egyféle eredetű', <<<'SQL'
            SELECT package_id, item_id FROM inbound_lines GROUP BY package_id, item_id HAVING COUNT(DISTINCT origin) > 1
            SQL);
        $empty('egy szállítmányon a kolliazonosító egyedi', <<<'SQL'
            SELECT n.shipment_id, p.package_number FROM inbound_packages p JOIN inbound_notices n ON n.id = p.notice_id
            GROUP BY n.shipment_id, p.package_number HAVING COUNT(*) > 1
            SQL);
        $empty('lezárt avizón nem marad nyitott ismeretlenáru-jelzés', <<<'SQL'
            SELECT g.id FROM inbound_unknown_goods g JOIN inbound_notices n ON n.id = g.notice_id
            WHERE g.status = 'OPEN' AND n.status IN ('CLOSED', 'CANCELLED')
            SQL);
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
