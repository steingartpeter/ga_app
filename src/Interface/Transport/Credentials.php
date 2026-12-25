<?php

declare(strict_types=1);

namespace App\Interface\Transport;

use SensitiveParameter;

/** Egy csatorna titkai a config/local.php fájlból. A kiíratása nem fedi fel az értékeket. */
final readonly class Credentials
{
    public function __construct(
        #[SensitiveParameter]
        public ?string $password = null,
        /** SFTP-kulcsos belépés: a titkos kulcs fájlja. */
        public ?string $privateKeyFile = null,
        #[SensitiveParameter]
        public ?string $passphrase = null,
        /** FTPS: saját hitelesítésszolgáltató tanúsítványa, ha a rendszeré nem elég. */
        public ?string $caFile = null,
    ) {
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['credentials' => '***'];
    }
}
