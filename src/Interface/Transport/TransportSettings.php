<?php

declare(strict_types=1);

namespace App\Interface\Transport;

/** A csatorna elérési adatai titok nélkül. */
final readonly class TransportSettings
{
    public function __construct(
        /** LOCAL, SFTP vagy FTPS. */
        public string $type,
        public string $directory,
        public ?string $archiveDirectory = null,
        public ?string $host = null,
        public ?int $port = null,
        public ?string $username = null,
        public ?string $secretKey = null,
        public ?string $hostKeyFingerprint = null,
    ) {
    }

    /** @param array<string, mixed> $row az interface_channels egy sora */
    public static function fromRow(array $row): self
    {
        return new self(
            $row['transport'],
            $row['directory'],
            $row['remote_archive_directory'],
            $row['host'],
            $row['port'] === null ? null : (int) $row['port'],
            $row['username'],
            $row['secret_key'],
            $row['host_key_fingerprint'],
        );
    }
}
