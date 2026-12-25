<?php

declare(strict_types=1);

namespace App\Interface\Storage;

/**
 * A letöltött fájlok helyi mappái. Csak generált nevet fogad el, a partner fájlneve útvonalba nem kerülhet.
 * A fájl állapotát az adatbázis adja; a mappa csak követi, ezért minden művelet megismételhető.
 */
final readonly class InboundStorage
{
    private const string NAME_PATTERN = '/\A\d{8}T\d{6}-[0-9a-f]{16}\.csv\z/';
    private const string PARTIAL_SUFFIX = '.part';

    public function __construct(private string $root)
    {
    }

    public static function newName(): string
    {
        return gmdate('Ymd\THis') . '-' . bin2hex(random_bytes(8)) . '.csv';
    }

    /** A letöltés ideiglenes célja; félkész letöltés így nem téveszthető össze kész fájllal. */
    public function partialPath(string $name): string
    {
        return $this->path(StorageFolder::Inbound, $name) . self::PARTIAL_SUFFIX;
    }

    /** @return array{int, string} méret és SHA-256 */
    public function partialFingerprint(string $name): array
    {
        $path = $this->partialPath($name);
        clearstatcache(true, $path);
        $size = @filesize($path);
        $sha256 = @hash_file('sha256', $path);
        if ($size === false || $sha256 === false) {
            throw new StorageException("A(z) {$name} letöltött fájl nem olvasható.");
        }

        return [$size, $sha256];
    }

    /** A kész letöltés az inbound mappába kerül, a megadott nevű fájl korábbi, azonos tartalmú példánya helyett. */
    public function keepPartial(string $partialName, string $name): void
    {
        self::rename($this->partialPath($partialName), $this->path(StorageFolder::Inbound, $name));
        foreach ([StorageFolder::Processing, StorageFolder::Error] as $folder) {
            $old = $this->path($folder, $name);
            if (is_file($old)) {
                unlink($old);
            }
        }
    }

    /** A keepPartial() visszavonása, ha a fájlt nem sikerült nyilvántartásba venni. */
    public function returnToPartial(string $name): void
    {
        self::rename($this->path(StorageFolder::Inbound, $name), $this->partialPath($name));
    }

    public function discardPartial(string $name): void
    {
        $path = $this->partialPath($name);
        if (is_file($path)) {
            unlink($path);
        }
    }

    /** Megszakadt folyamat félkész letöltései; csak a feldolgozó zárja alatt hívható. */
    public function discardAllPartials(): void
    {
        foreach ($this->entries(StorageFolder::Inbound) as $entry) {
            $name = substr($entry, 0, -strlen(self::PARTIAL_SUFFIX));
            if (str_ends_with($entry, self::PARTIAL_SUFFIX) && self::isValidName($name)) {
                $this->discardPartial($name);
            }
        }
    }

    /** @return list<string> */
    public function names(StorageFolder $folder): array
    {
        return array_values(array_filter($this->entries($folder), self::isValidName(...)));
    }

    /** Bárhol áll a fájl, a megadott mappába kerül; ha már ott van, nincs teendő. */
    public function moveTo(string $name, StorageFolder $folder): void
    {
        $current = $this->locate($name) ?? throw new StorageException("A(z) {$name} fájl nem található a tárolóban.");
        if ($current !== $folder) {
            self::rename($this->path($current, $name), $this->path($folder, $name));
        }
    }

    public function read(string $name): string
    {
        $folder = $this->locate($name) ?? throw new StorageException("A(z) {$name} fájl nem található a tárolóban.");
        $content = @file_get_contents($this->path($folder, $name));
        if ($content === false) {
            throw new StorageException("A(z) {$name} fájl nem olvasható.");
        }

        return $content;
    }

    /**
     * @return StorageFolder|null NULL csak akkor, ha a fájl biztosan hiányzik
     * @throws StorageException ha valamelyik mappa nem érhető el, így a hiány nem állapítható meg
     */
    public function locate(string $name): ?StorageFolder
    {
        $folders = [StorageFolder::Inbound, StorageFolder::Processing, StorageFolder::Error, StorageFolder::Archive];
        clearstatcache();
        $found = array_find($folders, fn (StorageFolder $folder): bool => is_file($this->path($folder, $name)));
        foreach ($found === null ? $folders : [] as $folder) {
            $path = "{$this->root}/{$folder->value}";
            if (!is_dir($path) || !is_readable($path) || !is_executable($path)) {
                throw new StorageException("A(z) {$folder->value} mappa nem érhető el.");
            }
        }

        return $found;
    }

    private static function isValidName(string $name): bool
    {
        return preg_match(self::NAME_PATTERN, $name) === 1;
    }

    /** @return list<string> */
    private function entries(StorageFolder $folder): array
    {
        $entries = @scandir("{$this->root}/{$folder->value}");
        if ($entries === false) {
            throw new StorageException("A(z) {$folder->value} mappa nem olvasható.");
        }

        return $entries;
    }

    private function path(StorageFolder $folder, string $name): string
    {
        if (!self::isValidName($name)) {
            throw new StorageException('Hibás tárolt fájlnév.');
        }

        return "{$this->root}/{$folder->value}/{$name}";
    }

    private static function rename(string $from, string $to): void
    {
        if (!@rename($from, $to)) {
            throw new StorageException('A(z) ' . basename($from) . ' fájl nem helyezhető át.');
        }
    }
}
