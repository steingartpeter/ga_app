<?php

declare(strict_types=1);

namespace App\Interface\Transport;

use CurlHandle;

/**
 * Az SFTP és az FTPS közös része. A hibaüzenet csak a cURL állandó hibaszövegét tartalmazza: a kiszolgáló
 * által küldött szöveg és a belépési adat nem juthat a naplóba.
 */
abstract class CurlTransport implements Transport
{
    private const int CONNECT_TIMEOUT_SECONDS = 15;
    private const int TOTAL_TIMEOUT_SECONDS = 300;
    /** Ennyi ideig álló átvitel megszakad. */
    private const int STALLED_SECONDS = 30;

    /** CURLE_REMOTE_FILE_NOT_FOUND; a PHP nem ad rá állandót. */
    private const int REMOTE_FILE_NOT_FOUND = 78;
    /** CURLE_REMOTE_DISK_FULL; a PHP nem ad rá állandót. */
    private const int REMOTE_DISK_FULL = 70;

    private const array FILE_ERRORS = [
        CURLE_FTP_ACCESS_DENIED,
        CURLE_FTP_COULDNT_RETR_FILE,
        CURLE_FTP_QUOTE_ERROR,
        CURLE_WRITE_ERROR,
        CURLE_FILESIZE_EXCEEDED,
        self::REMOTE_FILE_NOT_FOUND,
        self::REMOTE_DISK_FULL,
        CURLE_FTP_COULDNT_STOR_FILE,
    ];

    private ?CurlHandle $handle = null;

    public function __construct(
        protected readonly TransportSettings $settings,
        protected readonly Credentials $credentials,
        private readonly Deadline $deadline,
    ) {
        if (preg_match('/\A[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?\z/', $settings->host ?? '') !== 1) {
            throw new TransportException('A csatorna kiszolgálójának neve hiányzik vagy hibás.');
        }
        if (($settings->username ?? '') === '') {
            throw new TransportException('A csatorna felhasználóneve hiányzik.');
        }
        self::assertDirectory($settings->directory);
        if ($settings->archiveDirectory !== null) {
            self::assertDirectory($settings->archiveDirectory);
        }
    }

    final public function list(): RemoteListing
    {
        $buffer = new ListingBuffer();
        try {
            $this->run([
                CURLOPT_URL => $this->url(''),
                CURLOPT_DIRLISTONLY => true,
                CURLOPT_WRITEFUNCTION => static fn (CurlHandle $_, string $chunk): int => $buffer->append($chunk),
            ], fileOperation: false);
        } catch (TransportException $e) {
            // A korlátnál az átvitelt mi szakítjuk meg; az addig kapott nevek használhatók.
            if ($buffer->isComplete()) {
                throw $e;
            }
        }

        return $buffer->listing();
    }

    final public function stat(string $name): RemoteFile
    {
        RemoteName::assertSafe($name);
        $this->run([
            CURLOPT_URL => $this->url($name),
            CURLOPT_NOBODY => true,
            CURLOPT_FILETIME => true,
            CURLOPT_RETURNTRANSFER => true,
        ]);
        $size = curl_getinfo($this->handle, CURLINFO_CONTENT_LENGTH_DOWNLOAD_T);
        $time = curl_getinfo($this->handle, CURLINFO_FILETIME_T);

        return new RemoteFile($name, $size < 0 ? null : $size, $time < 0 ? null : $time);
    }

    final public function download(string $name, string $localPath, int $maxBytes): void
    {
        RemoteName::assertSafe($name);
        $target = LocalFile::create($localPath);
        $complete = false;
        $received = 0;
        try {
            $this->run([
                CURLOPT_URL => $this->url($name),
                // Az előre közölt méretre; a kiszolgáló téves adatát a fogadott bájtok számlálása védi ki.
                CURLOPT_MAXFILESIZE_LARGE => $maxBytes,
                CURLOPT_WRITEFUNCTION => static function (CurlHandle $_, string $chunk) use (
                    $target,
                    $maxBytes,
                    &$received,
                ): int {
                    $received += strlen($chunk);

                    return $received > $maxBytes ? 0 : (int) fwrite($target, $chunk);
                },
            ]);
            if (!fflush($target)) {
                throw new TransportException('A letöltött fájl nem írható a helyi mappába.');
            }
            $complete = true;
        } finally {
            fclose($target);
            if (!$complete) {
                unlink($localPath);
            }
        }
    }

    final public function delete(string $name): void
    {
        RemoteName::assertSafe($name);
        $this->command($this->deleteCommands($this->remotePath($this->settings->directory, $name)));
    }

    final public function archive(string $name, string $archivedName): void
    {
        RemoteName::assertSafe($name);
        RemoteName::assertSafe($archivedName);
        $this->command($this->renameCommands(
            $this->remotePath($this->settings->directory, $name),
            $this->remotePath(
                $this->settings->archiveDirectory
                    ?? throw new TransportException('A csatornának nincs archív mappája.'),
                $archivedName,
            ),
        ));
    }

    final public function upload(string $name, string $content): void
    {
        $partial = RemoteName::partial($name);
        $offset = 0;
        $this->run([
            CURLOPT_URL => $this->url($partial),
            CURLOPT_UPLOAD => true,
            CURLOPT_INFILESIZE_LARGE => strlen($content),
            CURLOPT_READFUNCTION => static function (CurlHandle $_, mixed $_file, int $length) use (
                $content,
                &$offset,
            ): string {
                $chunk = substr($content, $offset, $length);
                $offset += strlen($chunk);

                return $chunk;
            },
        ]);
        $path = $this->remotePath($this->settings->directory, $name);
        // Az SFTP-kiszolgálók többsége meglévő fájlra nem nevez át. A csillag miatt a hiányzó fájl törlése nem hiba.
        $this->command([
            ...array_map(static fn (string $command): string => "*{$command}", $this->deleteCommands($path)),
            ...$this->renameCommands($this->remotePath($this->settings->directory, $partial), $path),
        ]);
    }

    abstract protected function scheme(): string;

    /** Azonosítás, titkosítás és kiszolgáló-ellenőrzés. @return array<int, mixed> */
    abstract protected function connectionOptions(): array;

    /** A mappa útvonala az URL-ben: a kezdő perjel a kiszolgáló gyökerét jelenti, különben a belépési mappa az alap. */
    abstract protected function urlDirectory(string $directory): string;

    abstract protected function remotePath(string $directory, string $name): string;

    /** @return list<string> */
    abstract protected function deleteCommands(string $path): array;

    /** @return list<string> */
    abstract protected function renameCommands(string $from, string $to): array;

    /** @param list<string> $commands */
    private function command(array $commands): void
    {
        $this->run([
            CURLOPT_URL => $this->url(''),
            CURLOPT_NOBODY => true,
            CURLOPT_QUOTE => $commands,
            CURLOPT_RETURNTRANSFER => true,
        ] + $this->commandOptions());
    }

    /** @return array<int, mixed> */
    protected function commandOptions(): array
    {
        return [];
    }

    private function url(string $name): string
    {
        $path = $this->urlDirectory(trim($this->settings->directory, '/'));

        return "{$this->scheme()}://{$this->settings->host}/" . ($path === '' ? '' : "{$path}/") . rawurlencode($name);
    }

    /** @param array<int, mixed> $options */
    private function run(array $options, bool $fileOperation = true): string
    {
        // Egy leíró a csatorna minden műveletéhez: a reset a beállításokat törli, az élő kapcsolatot nem.
        $this->handle ??= curl_init();
        curl_reset($this->handle);
        $configured = @curl_setopt_array($this->handle, $options + $this->connectionOptions() + [
            CURLOPT_USERNAME => $this->settings->username,
            CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
            CURLOPT_TIMEOUT => $this->deadline->secondsAtMost(self::TOTAL_TIMEOUT_SECONDS),
            CURLOPT_LOW_SPEED_LIMIT => 1,
            CURLOPT_LOW_SPEED_TIME => self::STALLED_SECONDS,
            CURLOPT_NOSIGNAL => true,
        ]);
        if (!$configured) {
            // Például a kulcsellenőrzést nem támogató libcurl: ellenőrzés nélkül nem kapcsolódunk.
            throw new TransportException('A biztonságos kapcsolat beállítása ezen a kiszolgálón nem támogatott.');
        }
        $result = curl_exec($this->handle);
        $code = curl_errno($this->handle);
        if ($code !== CURLE_OK) {
            $message = "Az átvitel sikertelen (cURL {$code}: " . curl_strerror($code) . ').';
            throw $fileOperation && in_array($code, self::FILE_ERRORS, true)
                ? new RemoteFileException($message)
                : new TransportException($message);
        }

        return is_string($result) ? $result : '';
    }

    private static function assertDirectory(string $directory): void
    {
        if (!mb_check_encoding($directory, 'UTF-8')
            || preg_match('~[\\\\\p{C}]~u', $directory) === 1
            || array_intersect(explode('/', $directory), ['.', '..', '~']) !== []
        ) {
            throw new TransportException('A csatorna mappája hibásan van megadva.');
        }
    }
}
