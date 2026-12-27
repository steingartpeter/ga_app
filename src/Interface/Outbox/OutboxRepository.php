<?php

declare(strict_types=1);

namespace App\Interface\Outbox;

use App\Core\Repository;
use App\Core\UtcTime;
use App\Interface\Transport\TransportSettings;
use LogicException;
use PDO;

final class OutboxRepository extends Repository
{
    private const string SELECT = 'SELECT id, owner_id, file_name, content, status, attempt_count FROM outbox_messages';

    /**
     * A tulajdonos aktív kimenő csatornája; ha több is van, a legkisebb azonosítójú. NULL: még nincs ilyen.
     * A kimenő csatorna formátuma az üzenettípus nevével egyezik.
     */
    private const string OWNER_CHANNEL = "SELECT MIN(c.id) FROM interface_channels c
        JOIN interface_channel_owners co ON co.channel_id = c.id
        WHERE c.direction = 'OUTBOUND' AND c.is_active = 1";

    public function add(int $ownerId, string $type, int $referenceId, string $fileName, string $content): int
    {
        return $this->insert(
            'INSERT INTO outbox_messages (owner_id, channel_id, message_type, reference_id, file_name, content)
             VALUES (:owner_id, (' . self::OWNER_CHANNEL . ' AND co.owner_id = :channel_owner_id AND c.format = :format),
                 :message_type, :reference_id, :file_name, :content)',
            [
                'owner_id' => $ownerId,
                'channel_owner_id' => $ownerId,
                'format' => $type,
                'message_type' => $type,
                'reference_id' => $referenceId,
                'file_name' => $fileName,
                'content' => $content,
            ],
        );
    }

    /**
     * A csatorna nélküli vagy inaktivált csatornán várakozó sor a tulajdonosa aktív csatornájára kerül, ha van ilyen; az
     * újraindított sikertelen küldés is. Aktív csatornájú és már küldés alatt álló sor nem vándorol.
     */
    public function assignChannels(): void
    {
        $rows = $this->execute(
            'SELECT o.id, o.channel_id AS old_id, (' . self::OWNER_CHANNEL . " AND co.owner_id = o.owner_id
                    AND c.format = o.message_type) AS new_id
             FROM outbox_messages o LEFT JOIN interface_channels k ON k.id = o.channel_id
             WHERE o.status = 'PENDING' AND (o.channel_id IS NULL OR k.is_active = 0)
             HAVING new_id IS NOT NULL ORDER BY o.id",
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $this->execute(
                "UPDATE outbox_messages SET channel_id = :new_id
                 WHERE id = :id AND status = 'PENDING' AND channel_id <=> :old_id",
                $row,
            );
        }
    }

    /** Aktív csatornák, amelyeken esedékes küldés van. @return list<OutboundChannel> */
    public function dueChannels(): array
    {
        return array_map(static fn (array $row): OutboundChannel => new OutboundChannel(
            (int) $row['id'],
            $row['code'],
            TransportSettings::fromRow($row),
        ), $this->execute(
            "SELECT c.id, c.code, c.transport, c.host, c.port, c.username, c.secret_key, c.host_key_fingerprint,
                    c.directory, c.remote_archive_directory
             FROM interface_channels c
             WHERE c.direction = 'OUTBOUND' AND c.is_active = 1 AND EXISTS (
                 SELECT 1 FROM outbox_messages o
                 WHERE o.channel_id = c.id AND o.status = 'PENDING' AND o.next_attempt_at <= UTC_TIMESTAMP(3)
             )
             ORDER BY c.id",
        )->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return list<int> a legrégebben esedékes elöl */
    public function dueIds(int $channelId, int $limit): array
    {
        return $this->ids(
            "SELECT id FROM outbox_messages
             WHERE channel_id = :channel_id AND status = 'PENDING' AND next_attempt_at <= UTC_TIMESTAMP(3)
             ORDER BY next_attempt_at, id LIMIT {$limit}",
            ['channel_id' => $channelId],
        );
    }

    /** @return list<int> */
    public function sendingIds(): array
    {
        return $this->ids("SELECT id FROM outbox_messages WHERE status = 'SENDING' ORDER BY id", []);
    }

    public function lock(int $id): ?OutboxMessage
    {
        $row = $this->row(self::SELECT . ' WHERE id = :id FOR UPDATE', ['id' => $id]);

        return $row === null ? null : OutboxMessage::fromRow($row);
    }

    /** A küldés kezdete egyben új próbálkozás. */
    public function start(OutboxMessage $message): void
    {
        $this->changeStatus($message, OutboxStatus::Sending, 'attempt_count = attempt_count + 1');
    }

    public function markSent(OutboxMessage $message): void
    {
        $this->changeStatus($message, OutboxStatus::Sent, 'sent_at = UTC_TIMESTAMP(3), last_error = NULL');
    }

    public function postpone(OutboxMessage $message, int $seconds, string $error): void
    {
        $this->changeStatus(
            $message,
            OutboxStatus::Pending,
            'next_attempt_at = UTC_TIMESTAMP(3) + INTERVAL :seconds SECOND, last_error = :last_error',
            ['seconds' => $seconds, 'last_error' => mb_substr($error, 0, 500, 'UTF-8')],
        );
    }

    public function fail(OutboxMessage $message, string $error): void
    {
        $this->changeStatus($message, OutboxStatus::Failed, 'last_error = :last_error', [
            'last_error' => mb_substr($error, 0, 500, 'UTF-8'),
        ]);
    }

    /** Kézi újraindítás teljes próbálkozási kerettel; a legutóbbi hiba a következő eredményig látható marad. */
    public function restart(OutboxMessage $message): void
    {
        $this->changeStatus(
            $message,
            OutboxStatus::Pending,
            'attempt_count = 0, next_attempt_at = UTC_TIMESTAMP(3)',
        );
    }

    /**
     * A felületi lista: sikertelen, már hibázott és csatorna nélkül várakozó küldések, ISO UTC időpontokkal.
     *
     * @return list<array<string, mixed>>
     */
    public function problems(int $limit, int $offset): array
    {
        return UtcTime::rowsToIso($this->execute(
            "SELECT o.id, o.owner_id, w.code AS owner_code, c.code AS channel_code,
                    CASE WHEN o.channel_id IS NULL THEN 'NO_CHANNEL'
                         WHEN o.status <> 'FAILED' AND c.is_active = 0 THEN 'CHANNEL_INACTIVE'
                         WHEN o.status = 'FAILED' THEN 'FAILED'
                         ELSE 'RETRYING' END AS problem,
                    o.message_type, o.reference_id, o.file_name, o.status, o.attempt_count, o.next_attempt_at,
                    o.last_error, o.created_at
             FROM outbox_messages o
             JOIN owners w ON w.id = o.owner_id
             LEFT JOIN interface_channels c ON c.id = o.channel_id
             WHERE o.status <> 'SENT' AND (o.status = 'FAILED' OR o.channel_id IS NULL OR o.last_error IS NOT NULL
                   OR c.is_active = 0)
             ORDER BY o.id DESC LIMIT {$limit} OFFSET {$offset}",
        )->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @param array<string, int|string> $parameters */
    private function changeStatus(
        OutboxMessage $message,
        OutboxStatus $status,
        string $assignments,
        array $parameters = [],
    ): void {
        if (!$message->status->canChangeTo($status)) {
            throw new LogicException("Tiltott küldési állapotváltás: {$message->status->value} → {$status->value}.");
        }
        $this->execute(
            "UPDATE outbox_messages SET status = :status, {$assignments} WHERE id = :id",
            ['status' => $status->value, 'id' => $message->id, ...$parameters],
        );
    }
}
