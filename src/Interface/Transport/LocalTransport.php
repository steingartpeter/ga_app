<?php

declare(strict_types=1);

namespace App\Interface\Transport;

/**
 * Helyi vagy felcsatolt mappa, kizárólag a beállított gyökéren belül. A mappába a partner írhat, ezért a
 * szimbolikus hivatkozás elutasítva: azon át a kiszolgáló bármely olvasható fájlja bekerülhetne.
 */
final class LocalTransport implements Transport
{
    public function __construct(
        private readonly string $root,
        private readonly string $directory,
        private readonly ?string $archiveDirectory,
    ) {
    }

    public function list(): RemoteListing
    {
        $folder = @opendir($this->folder($this->directory));
        if ($folder === false) {
            throw new TransportException('A csatorna helyi mappája nem olvasható.');
        }
        $names = [];
        $bytes = 0;
        while (($name = readdir($folder)) !== false && $bytes <= RemoteListing::MAX_BYTES) {
            $bytes += strlen($name) + 1;
            if ($name !== '.' && $name !== '..') {
                $names[] = $name;
            }
        }
        closedir($folder);
        sort($names, SORT_STRING);

        return new RemoteListing($names, $name === false);
    }

    public function stat(string $name): RemoteFile
    {
        $stat = self::regularFile($this->path($name));

        return new RemoteFile($name, $stat['size'], $stat['mtime']);
    }

    public function download(string $name, string $localPath, int $maxBytes): void
    {
        $path = $this->path($name);
        $expected = self::regularFile($path);
        $source = @fopen($path, 'rb');
        if ($source === false) {
            throw new RemoteFileException('A fájl nem olvasható.');
        }
        $complete = false;
        $target = null;
        try {
            // Az ellenőrzés és a megnyitás között kicserélt fájl (hivatkozás) sem fogadható el.
            $opened = fstat($source);
            if ($opened === false || [$opened['dev'], $opened['ino']] !== [$expected['dev'], $expected['ino']]) {
                throw new RemoteFileException('A fájl megnyitás közben megváltozott.');
            }
            $target = LocalFile::create($localPath);
            $copied = stream_copy_to_stream($source, $target, $maxBytes + 1);
            if ($copied === false || !fflush($target)) {
                throw new TransportException('A fájl másolása megszakadt.');
            }
            if ($copied > $maxBytes) {
                throw new RemoteFileException("A fájl nagyobb a letölthető legnagyobb méretnél ({$maxBytes} bájt).");
            }
            $complete = true;
        } finally {
            fclose($source);
            if (is_resource($target)) {
                fclose($target);
                if (!$complete) {
                    unlink($localPath);
                }
            }
        }
    }

    public function delete(string $name): void
    {
        $path = $this->path($name);
        self::regularFile($path);
        if (!@unlink($path)) {
            throw new RemoteFileException('A fájl nem törölhető.');
        }
    }

    public function archive(string $name, string $archivedName): void
    {
        RemoteName::assertSafe($archivedName);
        if ($this->archiveDirectory === null) {
            throw new TransportException('A csatornának nincs archív mappája.');
        }
        $path = $this->path($name);
        self::regularFile($path);
        $target = $this->folder($this->archiveDirectory) . '/' . $archivedName;
        // A rename felülírná a már ott álló fájlt.
        if (file_exists($target) || !@rename($path, $target)) {
            throw new RemoteFileException('A fájl nem helyezhető át az archív mappába.');
        }
    }

    public function upload(string $name, string $content): void
    {
        $path = $this->path($name);
        $partial = $this->path(RemoteName::partial($name));
        // Az unlink a hivatkozást törli, nem a célját; az „x” mód pedig hivatkozáson át nem hoz létre fájlt.
        if (@lstat($partial) !== false && !@unlink($partial)) {
            throw new RemoteFileException('A korábbi félkész fájl nem törölhető.');
        }
        $file = @fopen($partial, 'xb');
        if ($file === false) {
            throw new RemoteFileException('A fájl nem hozható létre a csatorna mappájában.');
        }
        $complete = false;
        try {
            // A címzettnek olvasnia kell: a csoport jogát a mappa beállítása adja, másoknak nincs hozzáférése.
            $complete = @chmod($partial, 0640)
                && @fwrite($file, $content) === strlen($content)
                && fflush($file);
        } finally {
            $complete = fclose($file) && $complete;
            if (!$complete) {
                @unlink($partial);
            }
        }
        if (!$complete || !@rename($partial, $path)) {
            throw new RemoteFileException('A fájl nem írható a csatorna mappájába.');
        }
    }

    private function path(string $name): string
    {
        RemoteName::assertSafe($name);

        return $this->folder($this->directory) . '/' . $name;
    }

    /** A hivatkozásokat is feloldva a gyökéren belül kell lennie. */
    private function folder(string $directory): string
    {
        $root = $this->root === '' ? false : realpath($this->root);
        if ($root === false) {
            throw new TransportException('A helyi csatornák gyökérmappája (interface.local_root) nincs beállítva.');
        }
        $folder = str_contains($directory, "\0") ? false : realpath("{$root}/{$directory}");
        if ($folder === false || !is_dir($folder) || !str_starts_with("{$folder}/", rtrim($root, '/') . '/')) {
            throw new TransportException('A csatorna mappája nem létezik, vagy a megengedett gyökérmappán kívül van.');
        }

        return $folder;
    }

    /** @return array<array-key, int> */
    private static function regularFile(string $path): array
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false || ($stat['mode'] & 0o170000) !== 0o100000) {
            throw new RemoteFileException('A fájl nem létezik, vagy nem közönséges fájl.');
        }

        return $stat;
    }
}
