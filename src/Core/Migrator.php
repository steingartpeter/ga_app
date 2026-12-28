<?php

declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOException;

/**
 * Előrefelé haladó migrációs futtató.
 *
 * A MySQL DDL implicit commitot végez, ezért több utasítás nem fogható egy tranzakcióba.
 * Egy fájl emiatt pontosan egy utasítás: ezt a szerver maga hajtja végre teljesen vagy
 * sehogy. A futás előtt RUNNING bejegyzés készül, és ha a folyamat az eredmény rögzítése
 * előtt megszakad, ez ott marad, és minden további futást megállít.
 */
final class Migrator
{
    private const string FILE_PATTERN = '/^(\d{4})_[a-z0-9_]+\.sql$/';
    private const int LOCK_WAIT_SECONDS = 60;

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $directory,
    ) {
    }

    /**
     * Lefuttatja a hiányzó migrációkat.
     *
     * @param callable(string): void $onApplied a sikeres migráció nevét kapja
     * @return int a most lefuttatott migrációk száma
     */
    public function migrate(callable $onApplied): int
    {
        return $this->withLock(function () use ($onApplied): int {
            $pending = $this->verifiedPending();
            foreach ($pending as $version => $file) {
                $this->apply((string) $version, $file);
                $onApplied($file['name']);
            }

            return count($pending);
        });
    }

    /**
     * @return list<array{name: string, status: string}>
     */
    public function status(): array
    {
        $recorded = $this->recorded();
        $rows = [];
        foreach ($this->files() as $version => $file) {
            $row = $recorded[$version] ?? null;
            $changed = $row !== null && $row['checksum'] !== $file['checksum'];
            $rows[] = [
                'name' => $file['name'],
                'status' => ($row['status'] ?? 'PENDING') . ($changed ? ' (a fájl megváltozott)' : ''),
            ];
            unset($recorded[$version]);
        }
        foreach ($recorded as $row) {
            $rows[] = ['name' => $row['name'], 'status' => $row['status'] . ' (a fájl hiányzik)'];
        }

        return $rows;
    }

    /**
     * Megszakadt migráció lezárása, miután a kezelő ellenőrizte az adatbázist.
     *
     * @param bool $applied true: az utasítás hatása megvan; false: nincs meg, újra kell futtatni
     */
    public function resolve(string $version, bool $applied): void
    {
        $this->withLock(function () use ($version, $applied): void {
            $row = $this->recorded()[$version] ?? null;
            if ($row === null || $row['status'] !== 'RUNNING') {
                throw new MigrationException("A(z) {$version} migráció nincs megszakadt állapotban.");
            }
            if (!$applied) {
                $this->forget($version);
                return;
            }
            if (($this->files()[$version]['checksum'] ?? null) !== $row['checksum']) {
                throw new MigrationException(
                    "A(z) {$row['name']} fájl a megszakadt futás óta megváltozott vagy hiányzik. "
                    . 'Állítsd vissza a futtatott változatot.',
                );
            }
            $this->markApplied($version);
        });
    }

    /** @param array{name: string, checksum: string, sql: string} $file */
    private function apply(string $version, array $file): void
    {
        $this->pdo->prepare(
            "INSERT INTO schema_migrations (version, name, checksum, status) VALUES (?, ?, ?, 'RUNNING')",
        )->execute([$version, $file['name'], $file['checksum']]);

        try {
            $this->pdo->exec($file['sql']);
        } catch (PDOException $e) {
            // Szerverhibánál az egyetlen utasítás hatása biztosan elmaradt. A 2000-es kódok
            // klienshibák (pl. megszakadt kapcsolat): ott az eredmény ismeretlen.
            $code = (int) ($e->errorInfo[1] ?? 0);
            if ($code >= 1000 && ($code < 2000 || $code >= 3000)) {
                $this->forget($version);
                throw new MigrationException(
                    "A(z) {$file['name']} migráció hibára futott, az adatbázist nem változtatta meg. "
                    . 'Javítás után futtasd újra.' . self::hint($file['sql']) . "\nMySQL: {$e->getMessage()}",
                    previous: $e,
                );
            }
            throw new MigrationException(
                "A(z) {$file['name']} migráció közben megszakadt a kapcsolat, az eredménye ismeretlen.\n"
                . "MySQL: {$e->getMessage()}",
                previous: $e,
            );
        }

        $this->markApplied($version);
    }

    /** A fájl „-- Hiba esetén: …” megjegyzése: a kezelő teendője, ha a meglévő adat nem felel meg az új szabálynak. */
    private static function hint(string $sql): string
    {
        return preg_match('/^-- Hiba esetén: (.+)$/m', $sql, $match) === 1 ? "\nLehetséges ok: {$match[1]}" : '';
    }

    /**
     * Összeveti a fájlokat a nyilvántartással, és eltérésnél megáll.
     *
     * @return array<array-key, array{name: string, checksum: string, sql: string}>
     */
    private function verifiedPending(): array
    {
        $files = $this->files();
        $recorded = $this->recorded();

        foreach ($recorded as $version => $row) {
            if ($row['status'] !== 'APPLIED') {
                throw new MigrationException(
                    "A(z) {$row['name']} migráció korábban megszakadt, az eredménye ismeretlen.\n"
                    . "Nézd meg az adatbázisban, hogy az utasítás hatása megvan-e, majd futtasd:\n"
                    . "  php bin/migrate.php resolve {$version} applied   (megvan)\n"
                    . "  php bin/migrate.php resolve {$version} pending   (nincs meg, fusson újra)",
                );
            }
            if (!isset($files[$version])) {
                throw new MigrationException("A lefuttatott {$row['name']} migráció fájlja hiányzik.");
            }
            if ($files[$version]['checksum'] !== $row['checksum']) {
                throw new MigrationException(
                    "A lefuttatott {$row['name']} migráció tartalma megváltozott. "
                    . 'Állítsd vissza az eredetit, a módosítást pedig írd új migrációba.',
                );
            }
        }

        $pending = array_diff_key($files, $recorded);
        $last = $recorded === [] ? 0 : max(array_map(intval(...), array_keys($recorded)));
        foreach ($pending as $version => $file) {
            if ((int) $version < $last) {
                throw new MigrationException(
                    "A(z) {$file['name']} sorszáma kisebb, mint az utoljára lefuttatotté. Adj neki új, nagyobb sorszámot.",
                );
            }
        }

        return $pending;
    }

    /** @return array<array-key, array{name: string, checksum: string, sql: string}> */
    private function files(): array
    {
        $names = is_dir($this->directory) ? scandir($this->directory) : false;
        if ($names === false) {
            throw new MigrationException('A migrációk mappája nem olvasható.');
        }

        $files = [];
        foreach ($names as $name) {
            if (!str_ends_with($name, '.sql')) {
                continue;
            }
            if (preg_match(self::FILE_PATTERN, $name, $match) !== 1) {
                throw new MigrationException("Hibás migrációs fájlnév: {$name}. Elvárt forma: NNNN_leiras.sql");
            }
            if (isset($files[$match[1]])) {
                throw new MigrationException("Két migráció sorszáma azonos: {$match[1]}.");
            }
            $sql = file_get_contents($this->directory . '/' . $name);
            if ($sql === false) {
                throw new MigrationException("A(z) {$name} fájl nem olvasható.");
            }
            // A sorvégek eltérése (Git, Windows) nem számít módosításnak.
            $sql = str_replace("\r\n", "\n", $sql);
            $files[$match[1]] = ['name' => $name, 'checksum' => hash('sha256', $sql), 'sql' => $sql];
        }

        return $files;
    }

    /** @return array<array-key, array{name: string, checksum: string, status: string}> */
    private function recorded(): array
    {
        try {
            $rows = $this->pdo->query('SELECT version, name, checksum, status FROM schema_migrations ORDER BY version');
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) === 1146) {
                return []; // Még nem futott migráció.
            }
            throw $e;
        }

        return array_column($rows->fetchAll(), null, 'version');
    }

    private function markApplied(string $version): void
    {
        $this->pdo->prepare(
            "UPDATE schema_migrations SET status = 'APPLIED', finished_at = UTC_TIMESTAMP(3) WHERE version = ?",
        )->execute([$version]);
    }

    private function forget(string $version): void
    {
        $this->pdo->prepare("DELETE FROM schema_migrations WHERE version = ? AND status = 'RUNNING'")
            ->execute([$version]);
    }

    /**
     * A zár a kapcsolathoz kötött: a folyamat leállásakor magától megszűnik, implicit commitkor viszont megmarad.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function withLock(callable $work): mixed
    {
        $version = (string) $this->pdo->query('SELECT VERSION()')->fetchColumn();
        if (stripos($version, 'mariadb') !== false || version_compare($version, '8.4', '<')) {
            throw new MigrationException("MySQL 8.4 vagy újabb szükséges, a szerver verziója: {$version}.");
        }

        $lock = "CONCAT('migrate:', SHA1(DATABASE()))";
        if ((int) $this->pdo->query("SELECT GET_LOCK({$lock}, 0)")->fetchColumn() !== 1) {
            throw new MigrationException('Már fut egy másik migráció ezen az adatbázison.');
        }

        try {
            // Foglalt táblánál hibát adjon, ne várjon korlátlanul.
            $this->pdo->exec('SET SESSION lock_wait_timeout = ' . self::LOCK_WAIT_SECONDS);
            $this->pdo->exec(
                "CREATE TABLE IF NOT EXISTS schema_migrations (
                    version     CHAR(4) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                    name        VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                    checksum    CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                    status      VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                    started_at  DATETIME(3) NOT NULL DEFAULT (UTC_TIMESTAMP(3)),
                    finished_at DATETIME(3) NULL,
                    PRIMARY KEY (version),
                    CONSTRAINT ck_schema_migrations_status CHECK (status IN ('RUNNING', 'APPLIED'))
                ) ENGINE=InnoDB",
            );

            return $work();
        } finally {
            try {
                $this->pdo->query("SELECT RELEASE_LOCK({$lock})")->fetchColumn();
            } catch (PDOException) {
                // Megszakadt kapcsolatnál a szerver már elengedte; ne takarja el az eredeti hibát.
            }
        }
    }
}
