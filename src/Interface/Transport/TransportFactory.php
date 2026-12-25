<?php

declare(strict_types=1);

namespace App\Interface\Transport;

final readonly class TransportFactory
{
    /** @param string $localRoot a LOCAL csatornák gyökérmappája; üresen LOCAL csatorna nem használható */
    public function __construct(private SecretStore $secrets, private string $localRoot)
    {
    }

    public function create(TransportSettings $settings, Deadline $deadline): Transport
    {
        return match ($settings->type) {
            'LOCAL' => new LocalTransport($this->localRoot, $settings->directory, $settings->archiveDirectory),
            'SFTP' => new SftpTransport($settings, $this->credentials($settings), $deadline),
            'FTPS' => new FtpsTransport($settings, $this->credentials($settings), $deadline),
            default => throw new TransportException('Ismeretlen átviteli mód.'),
        };
    }

    private function credentials(TransportSettings $settings): Credentials
    {
        return $this->secrets->get($settings->secretKey ?? '');
    }
}
