<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

use App\Core\Repository;
use App\Interface\Transport\RemoteFile;
use PDO;

/**
 * A távoli fájlok előző futáskor látott adatai. Lenyomat nélkül: a „stabil méret” módszer emlékezete. Lenyomattal:
 * a fájl már nyilvántartásba került, csak az eltávolítása van hátra.
 */
final class RemoteFileRepository extends Repository
{
    public function wasSeenUnchanged(int $channelId, RemoteFile $file): bool
    {
        return $this->row(
            'SELECT size_bytes FROM interface_remote_files
             WHERE channel_id = :channel_id AND remote_name = :remote_name
               AND size_bytes = :size_bytes AND modified_at = :modified_at',
            self::parameters($channelId, $file),
        ) !== null;
    }

    /** Változatlan, már nyilvántartásba vett fájl. */
    public function isRegistered(int $channelId, RemoteFile $file): bool
    {
        return $this->row(
            'SELECT size_bytes FROM interface_remote_files
             WHERE channel_id = :channel_id AND remote_name = :remote_name
               AND size_bytes = :size_bytes AND modified_at = :modified_at AND sha256 IS NOT NULL',
            self::parameters($channelId, $file),
        ) !== null;
    }

    /** @return list<string> a nyilvántartásba vett, de még el nem távolított fájlok neve */
    public function registeredNames(int $channelId): array
    {
        return $this->execute(
            'SELECT remote_name FROM interface_remote_files WHERE channel_id = :channel_id AND sha256 IS NOT NULL',
            ['channel_id' => $channelId],
        )->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @param string|null $sha256 a nyilvántartásba vett tartalom lenyomata; NULL, ha a fájl még nem töltődött le */
    public function remember(int $channelId, RemoteFile $file, ?string $sha256 = null): void
    {
        $this->execute(
            'INSERT INTO interface_remote_files (channel_id, remote_name, size_bytes, modified_at, sha256)
             VALUES (:channel_id, :remote_name, :size_bytes, :modified_at, :sha256) AS seen
             ON DUPLICATE KEY UPDATE size_bytes = seen.size_bytes, modified_at = seen.modified_at,
                 sha256 = seen.sha256, seen_at = UTC_TIMESTAMP(3)',
            [...self::parameters($channelId, $file), 'sha256' => $sha256],
        );
    }

    /**
     * Az eltűnt fájlok törlése: azonos néven később érkező másik fájl ne számítson már látottnak.
     *
     * @param list<string> $present
     */
    public function forgetMissing(int $channelId, array $present): void
    {
        $seen = $this->execute(
            'SELECT remote_name FROM interface_remote_files WHERE channel_id = :channel_id',
            ['channel_id' => $channelId],
        )->fetchAll(PDO::FETCH_COLUMN);
        foreach (array_diff($seen, $present) as $name) {
            $this->forget($channelId, $name);
        }
    }

    public function forget(int $channelId, string $name): void
    {
        $this->execute(
            'DELETE FROM interface_remote_files WHERE channel_id = :channel_id AND remote_name = :remote_name',
            ['channel_id' => $channelId, 'remote_name' => $name],
        );
    }

    /** @return array<string, int|string|null> */
    private static function parameters(int $channelId, RemoteFile $file): array
    {
        return [
            'channel_id' => $channelId,
            'remote_name' => $file->name,
            'size_bytes' => $file->sizeBytes,
            'modified_at' => $file->modifiedAt === null ? null : gmdate('Y-m-d H:i:s', $file->modifiedAt),
        ];
    }
}
