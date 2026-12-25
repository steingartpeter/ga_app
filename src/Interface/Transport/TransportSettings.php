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
}
