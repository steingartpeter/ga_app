<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

use App\Core\TransactionManager;
use App\Domain\Shared\BusyException;
use App\Interface\Parser\ColliList;
use App\Interface\Parser\ColliListParser;
use App\Interface\Parser\FileError;
use App\Interface\Parser\FileErrorCode;
use App\Interface\Storage\InboundStorage;
use App\Interface\Storage\StorageException;
use App\Interface\Storage\StorageFolder;
use LogicException;

/**
 * Egy letöltött fájl feldolgozása (spec-02, 3.1, 6–7. lépés). Fájlművelet csak tranzakción kívül fut.
 *
 * Az adatbázis az irányadó, a mappa követi: az avizó és a PROCESSED állapot együtt véglegesül. Ha a folyamat
 * bárhol megszakad, a recover() a fájlt újra sorba állítja, vagy csak az áthelyezést pótolja.
 */
final readonly class InboundFileProcessor
{
    /** Ennyi megszakadt próbálkozás után a fájl hibás lesz: ne vigye magával minden futás folyamatát. */
    private const int MAX_OPEN_ATTEMPTS = 5;

    public function __construct(
        private TransactionManager $transactions,
        private InboundFileRepository $files,
        private ChannelRepository $channels,
        private NoticeImporter $importer,
        private ColliListParser $parser,
        private InboundStorage $storage,
    ) {
    }

    /**
     * @return InboundFileStatus PROCESSED vagy FAILED; RECEIVED, ha zárolási ütközés miatt a következő futásra vár;
     *                           nem várakozó fájlnál a változatlan állapota
     * @throws StorageException ha a helyi tároló nem használható; a fájl ilyenkor a következő futásra vár
     */
    public function process(int $fileId): InboundFileStatus
    {
        try {
            $file = $this->start($fileId);
        } catch (BusyException) {
            return InboundFileStatus::Received;
        }
        if ($file->status !== InboundFileStatus::Processing) {
            return $file->status;
        }

        try {
            $list = $this->read($file);
        } catch (StorageException $e) {
            $this->release($file->id);
            throw $e;
        }
        try {
            $errors = $this->import($file, $list);
            if ($errors !== []) {
                $this->fail($file, $errors);
            }
        } catch (BusyException) {
            // Nem tartalmi hiba: a fájl hiba nélkül vár tovább, és a próbálkozás sem számít.
            $this->transactions->run(fn () => $this->files->postpone($this->lockProcessing($file->id)));
            $this->storage->moveTo($file->storedName, StorageFolder::Inbound);

            return InboundFileStatus::Received;
        }
        if ($errors !== []) {
            $this->moveToError($file);

            return InboundFileStatus::Failed;
        }
        $this->storage->moveTo($file->storedName, StorageFolder::Archive);

        return InboundFileStatus::Processed;
    }

    /**
     * Megszakadt futás helyreállítása. Csak a feldolgozó folyamat zárja alatt hívható, mert a PROCESSING állapotú
     * fájlt gazdátlannak tekinti.
     */
    public function recover(ImportReport $report): void
    {
        foreach ($this->files->idsByStatus(InboundFileStatus::Processing) as $id) {
            if ($this->release($id) === InboundFileStatus::Failed) {
                $report->finished($id, InboundFileStatus::Failed);
            }
        }

        foreach ([StorageFolder::Inbound, StorageFolder::Processing] as $folder) {
            foreach ($this->storage->names($folder) as $name) {
                $status = $this->files->findByStoredName($name)?->status;
                $target = match ($status) {
                    InboundFileStatus::Processed => StorageFolder::Archive,
                    InboundFileStatus::Received, InboundFileStatus::Processing => StorageFolder::Inbound,
                    InboundFileStatus::Failed, InboundFileStatus::Rejected, null => StorageFolder::Error,
                };
                $this->storage->moveTo($name, $target);
                if ($status === null) {
                    $report->problem(
                        'Nyilvántartásba nem vett fájl a tárolóban, az error mappába került.',
                        ['stored_name' => $name],
                    );
                }
            }
        }
    }

    /** @return list<FileError> üres, ha az avizó létrejött */
    private function import(InboundFile $file, ColliList $list): array
    {
        try {
            $this->transactions->run(function () use ($file, $list): void {
                $locked = $this->lockProcessing($file->id);
                $this->importer->import($file->id, $list, $this->channels->owners($file->channelId));
                $this->files->changeStatus($locked, InboundFileStatus::Processed);
            });
        } catch (InvalidFile $e) {
            return $e->errors;
        }

        return [];
    }

    /** Megszakadt feldolgozás után a fájl újra várakozik, a próbálkozások elfogyása után hibás. */
    private function release(int $fileId): InboundFileStatus
    {
        return $this->transactions->run(function () use ($fileId): InboundFileStatus {
            $file = $this->lockProcessing($fileId);
            if ($this->files->openAttempts($file) < self::MAX_OPEN_ATTEMPTS) {
                $this->files->changeStatus($file, InboundFileStatus::Received);

                return InboundFileStatus::Received;
            }
            $this->files->addError($fileId, $file->attemptCount, null, new FileError(
                FileErrorCode::ProcessingInterrupted,
                'A feldolgozás ' . self::MAX_OPEN_ATTEMPTS . ' alkalommal technikai okból megszakadt. A tartalom nem '
                . 'biztos, hogy hibás: az ok a naplóban látható, a megszüntetése után a fájl újraindítható.',
            ));
            $this->files->changeStatus($file, InboundFileStatus::Failed);

            return InboundFileStatus::Failed;
        });
    }

    private function start(int $fileId): InboundFile
    {
        return $this->transactions->run(function () use ($fileId): InboundFile {
            $file = $this->lock($fileId);
            if ($file->status !== InboundFileStatus::Received) {
                return $file;
            }
            $this->files->changeStatus($file, InboundFileStatus::Processing);

            return $this->lock($fileId);
        });
    }

    private function read(InboundFile $file): ColliList
    {
        // Csak a biztosan hiányzó fájl a fájl hibája; az el nem érhető tároló technikai hiba, és kivételként megy tovább.
        $content = null;
        if ($this->storage->locate($file->storedName) !== null) {
            $this->storage->moveTo($file->storedName, StorageFolder::Processing);
            $content = $this->storage->read($file->storedName);
        }
        if ($content === null || !hash_equals($file->sha256, hash('sha256', $content))) {
            return new ColliList([], [new FileError(
                FileErrorCode::FileUnavailable,
                'A letöltött fájl hiányzik a tárolóból, vagy a tartalma megváltozott. A küldőnek újra be kell küldenie.',
            )]);
        }

        return $this->parser->parse($content);
    }

    /** @param non-empty-list<FileError> $errors */
    private function fail(InboundFile $file, array $errors): void
    {
        $this->transactions->run(function () use ($file, $errors): void {
            $locked = $this->lockProcessing($file->id);
            $owners = $this->channels->owners($file->channelId);
            foreach ($errors as $error) {
                $ownerId = $error->supplierCode === null ? null : ($owners[$error->supplierCode] ?? null)?->ownerId;
                $this->files->addError($file->id, $file->attemptCount, $ownerId, $error);
            }
            $this->files->changeStatus($locked, InboundFileStatus::Failed);
        });
    }

    private function moveToError(InboundFile $file): void
    {
        if ($this->storage->locate($file->storedName) !== null) {
            $this->storage->moveTo($file->storedName, StorageFolder::Error);
        }
    }

    private function lock(int $id): InboundFile
    {
        return $this->files->lock($id) ?? throw new LogicException("A(z) {$id} bejövő fájl nem létezik.");
    }

    private function lockProcessing(int $id): InboundFile
    {
        $file = $this->lock($id);
        if ($file->status !== InboundFileStatus::Processing) {
            throw new LogicException("A(z) {$id} bejövő fájl állapota feldolgozás közben megváltozott.");
        }

        return $file;
    }
}
