<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

use App\Core\Repository;
use PDO;

final class ChannelRepository extends Repository
{
    /** @return list<Channel> */
    public function activeInbound(): array
    {
        return array_map(Channel::fromRow(...), $this->execute(
            "SELECT id, code, transport, host, port, username, secret_key, host_key_fingerprint, directory,
                    file_pattern, completeness, after_download, remote_archive_directory
             FROM interface_channels
             WHERE direction = 'INBOUND' AND format = 'COLLI_LIST' AND is_active = 1
             ORDER BY id",
        )->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array<array-key, ChannelOwner> beszállító-azonosító szerint */
    public function owners(int $channelId): array
    {
        $owners = [];
        $rows = $this->execute(
            'SELECT owner_id, external_code, customer_number FROM interface_channel_owners WHERE channel_id = :channel_id',
            ['channel_id' => $channelId],
        );
        foreach ($rows as $row) {
            $owners[$row['external_code']] = new ChannelOwner(
                (int) $row['owner_id'],
                $row['external_code'],
                $row['customer_number'],
            );
        }

        return $owners;
    }
}
