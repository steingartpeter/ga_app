<?php

declare(strict_types=1);

namespace App\Interface\Transport;

use SensitiveParameter;

/** A config/local.php interface.secrets szakasza; a csatorna csak a kulcs nevét ismeri. */
final readonly class SecretStore
{
    /** @param array<string, array<string, string>> $secrets */
    public function __construct(
        #[SensitiveParameter]
        private array $secrets,
    ) {
    }

    public function get(string $key): Credentials
    {
        $secret = $this->secrets[$key] ?? null;
        if (!is_array($secret)) {
            throw new TransportException("A(z) „{$key}” titok hiányzik a config/local.php interface.secrets szakaszából.");
        }

        return new Credentials(
            $secret['password'] ?? null,
            $secret['private_key_file'] ?? null,
            $secret['passphrase'] ?? null,
            $secret['ca_file'] ?? null,
        );
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['secrets' => '***'];
    }
}
