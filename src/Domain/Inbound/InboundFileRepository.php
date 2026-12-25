<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

use App\Core\Repository;
use App\Interface\Parser\FileError;
use LogicException;

final class InboundFileRepository extends Repository
{
    private const string SELECT = 'SELECT id, channel_id, original_name, stored_name, sha256, status, attempt_count
        FROM inbound_files';

    public function find(int $id): ?InboundFile
    {
        return self::file($this->row(self::SELECT . ' WHERE id = :id', ['id' => $id]));
    }

    public function lock(int $id): ?InboundFile
    {
        return self::file($this->row(self::SELECT . ' WHERE id = :id FOR UPDATE', ['id' => $id]));
    }

    public function findBySha256(string $sha256): ?InboundFile
    {
        return self::file($this->row(self::SELECT . ' WHERE sha256 = :sha256', ['sha256' => $sha256]));
    }

    public function findByStoredName(string $name): ?InboundFile
    {
        return self::file($this->row(self::SELECT . ' WHERE stored_name = :stored_name', ['stored_name' => $name]));
    }

    /** @return list<int> érkezési sorrendben, de a már megszakadt fájlok a végén: a többit ne tartsák fel */
    public function idsByStatus(InboundFileStatus $status): array
    {
        return $this->ids(
            'SELECT id FROM inbound_files WHERE status = :status ORDER BY attempt_count, received_at, id',
            ['status' => $status->value],
        );
    }

    /** Már ismert tartalomnál 1062-es hibát ad. */
    public function add(int $channelId, string $originalName, string $storedName, int $sizeBytes, string $sha256): int
    {
        return $this->insert(
            'INSERT INTO inbound_files (channel_id, original_name, stored_name, size_bytes, sha256)
             VALUES (:channel_id, :original_name, :stored_name, :size_bytes, :sha256)',
            [
                'channel_id' => $channelId,
                'original_name' => $originalName,
                'stored_name' => $storedName,
                'size_bytes' => $sizeBytes,
                'sha256' => $sha256,
            ],
        );
    }

    /** Állapotváltás a már zárolt soron; a feldolgozás kezdete egyben új próbálkozás. */
    public function changeStatus(
        InboundFile $file,
        InboundFileStatus $status,
        ?int $rejectedBy = null,
        ?string $rejectionReason = null,
    ): void {
        if (!$file->status->canChangeTo($status)) {
            throw new LogicException("Tiltott fájlállapot-váltás: {$file->status->value} → {$status->value}.");
        }
        $finished = in_array(
            $status,
            [InboundFileStatus::Processed, InboundFileStatus::Failed, InboundFileStatus::Rejected],
            true,
        );
        $this->execute(
            'UPDATE inbound_files
             SET status = :status,
                 attempt_count = attempt_count + :started,
                 finished_at = ' . ($finished ? 'UTC_TIMESTAMP(3)' : 'NULL') . ',
                 rejected_by = :rejected_by,
                 rejection_reason = :rejection_reason
             WHERE id = :id',
            [
                'status' => $status->value,
                'started' => $status === InboundFileStatus::Processing ? 1 : 0,
                'rejected_by' => $rejectedBy,
                'rejection_reason' => $rejectionReason,
                'id' => $file->id,
            ],
        );
    }

    /** Zárolási ütközés utáni várakozás: nem számít próbálkozásnak, akárhányszor ismétlődhet. */
    public function postpone(InboundFile $file): void
    {
        $this->changeStatus($file, InboundFileStatus::Received);
        $this->execute(
            'UPDATE inbound_files SET attempt_count = attempt_count - 1 WHERE id = :id',
            ['id' => $file->id],
        );
    }

    /**
     * Az utolsó lezárt feldolgozás óta megkezdett próbálkozások száma. A hibával lezárt próbálkozásnak mindig van
     * hibasora, ezért külön számláló nem kell, és az újraindított fájl újra a teljes keretet kapja.
     */
    public function openAttempts(InboundFile $file): int
    {
        $last = $this->row(
            'SELECT COALESCE(MAX(attempt), 0) AS attempt FROM inbound_file_errors WHERE inbound_file_id = :id',
            ['id' => $file->id],
        );

        return $file->attemptCount - (int) $last['attempt'];
    }

    /** Az ismét beküldött tartalom arra a csatornára érvényes, amelyen most megérkezett. */
    public function changeOrigin(int $id, int $channelId, string $originalName): void
    {
        $this->execute(
            'UPDATE inbound_files SET channel_id = :channel_id, original_name = :original_name WHERE id = :id',
            ['channel_id' => $channelId, 'original_name' => $originalName, 'id' => $id],
        );
    }

    public function addError(int $fileId, int $attempt, ?int $ownerId, FileError $error): void
    {
        $this->execute(
            'INSERT INTO inbound_file_errors
                 (inbound_file_id, attempt, owner_id, line_number, field, received_value, code, message)
             VALUES (:inbound_file_id, :attempt, :owner_id, :line_number, :field, :received_value, :code, :message)',
            [
                'inbound_file_id' => $fileId,
                'attempt' => $attempt,
                'owner_id' => $ownerId,
                'line_number' => $error->lineNumber,
                'field' => $error->field,
                'received_value' => $error->receivedValue === null ? null : mb_substr($error->receivedValue, 0, 255, 'UTF-8'),
                'code' => $error->code->value,
                'message' => mb_substr($error->message, 0, 500, 'UTF-8'),
            ],
        );
    }

    /** @param array<string, mixed>|null $row */
    private static function file(?array $row): ?InboundFile
    {
        return $row === null ? null : InboundFile::fromRow($row);
    }
}
