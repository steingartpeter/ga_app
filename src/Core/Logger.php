<?php

declare(strict_types=1);

namespace App\Core;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/**
 * Naponta új naplófájl, soronként egy JSON-bejegyzés: a kívülről érkező szöveg így nem hamisíthat naplósort.
 * Jelszó, kulcs és tételérték nem kerülhet bele; kivételnek csak az üzenete adható át, a hívási verem nem.
 */
final readonly class Logger
{
    public function __construct(private string $directory, private string $channel)
    {
    }

    /** @param array<string, int|string|null> $context */
    public function info(string $message, array $context = []): void
    {
        $this->write('INFO', $message, $context);
    }

    /** @param array<string, int|string|null> $context */
    public function warning(string $message, array $context = []): void
    {
        $this->write('WARNING', $message, $context);
    }

    /** @param array<string, int|string|null> $context */
    public function error(string $message, array $context = []): void
    {
        $this->write('ERROR', $message, $context);
    }

    /** @param array<string, int|string|null> $context */
    private function write(string $level, string $message, array $context): void
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $line = json_encode(
            ['time' => $now->format('Y-m-d\TH:i:s.v\Z'), 'level' => $level, 'message' => $message, ...$context],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
        );
        $file = "{$this->directory}/{$this->channel}-{$now->format('Y-m-d')}.log";
        $handle = @fopen($file, 'ab');
        if ($handle === false) {
            throw new RuntimeException('A naplófájl nem írható: ellenőrizze a storage/logs mappát.');
        }
        // Az umask értékétől függetlenül csak a futtató felhasználó olvashatja; az első sor előtt még üres.
        @chmod($file, 0600);
        flock($handle, LOCK_EX);
        $written = fwrite($handle, $line . "\n");
        fclose($handle);
        if ($written !== strlen($line) + 1) {
            throw new RuntimeException('A naplófájl nem írható: ellenőrizze a szabad helyet.');
        }
    }
}
