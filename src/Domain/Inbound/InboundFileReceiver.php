<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

use App\Core\TransactionManager;
use App\Domain\Shared\AuditLog;
use App\Interface\Storage\InboundStorage;
use App\Interface\Transport\Deadline;
use App\Interface\Transport\RemoteFile;
use App\Interface\Transport\RemoteFileException;
use App\Interface\Transport\RemoteName;
use App\Interface\Transport\Transport;
use App\Interface\Transport\TransportException;
use App\Interface\Transport\TransportFactory;
use LogicException;
use PDOException;

/**
 * Egy csatorna kész fájljainak letöltése és nyilvántartásba vétele (spec-02, 3.1, 1–5. lépés). A távoli fájl csak a
 * nyilvántartásba vétel után, és csak akkor törlődik, ha közben nem cserélték ki.
 */
final readonly class InboundFileReceiver
{
    public function __construct(
        private TransactionManager $transactions,
        private TransportFactory $transports,
        private InboundStorage $storage,
        private InboundFileRepository $files,
        private RemoteFileRepository $remoteFiles,
        private AuditLog $audit,
        /** A letöltés korlátja; a tartalom kisebb korlátját az értelmező ellenőrzi, hogy látható hiba készüljön róla. */
        private int $maxDownloadBytes,
        /** Egy csatornáról egy futásban legfeljebb ennyi fájl töltődik le, vagy bukik el; a maradék a következőé. */
        private int $maxFiles,
        private int $maxSeconds,
    ) {
    }

    /** @throws TransportException ha a csatorna nem használható */
    public function fetch(Channel $channel, ImportReport $report): void
    {
        $deadline = Deadline::after($this->maxSeconds);
        $transport = $this->transports->create($channel->transport, $deadline);
        $listing = $transport->list();
        $names = array_values(array_filter($listing->names, $channel->matches(...)));
        if ($listing->isComplete) {
            $this->remoteFiles->forgetMissing($channel->id, $names);
        } else {
            $report->limitReached('A távoli mappa listája túl hosszú, csak az eleje látható.', [
                'channel' => $channel->code, 'names' => count($listing->names),
            ]);
        }

        $attempts = 0;
        foreach ($this->ordered($channel, $names) as $index => $name) {
            if ($attempts >= $this->maxFiles || $deadline->isExpired()) {
                $report->limitReached('A csatorna elérte a futásonkénti korlátját, a maradék a következő futásban jön.', [
                    'channel' => $channel->code, 'remaining' => count($names) - $index,
                ]);
                break;
            }
            try {
                RemoteName::assertSafe($name);
                $attempts += $this->fetchFile($channel, $transport, $name, $report) ? 1 : 0;
            } catch (RemoteFileException $e) {
                $attempts++;
                $report->problem($e->getMessage(), ['channel' => $channel->code, 'file' => $name]);
            } catch (TransportException $e) {
                $report->info('A csatorna letöltése ennél a fájlnál szakadt meg.', [
                    'channel' => $channel->code, 'file' => $name,
                ]);
                throw $e;
            }
        }
    }

    /**
     * Az újak elöl, az eltávolításra várók a végén. Az újak véletlen sorrendben kerülnek sorra, hogy a mappa
     * elején álló, tartósan hibás vagy a csatornát megszakító fájl ne szorítsa ki végleg a többit.
     *
     * @param list<string> $names
     * @return list<string>
     */
    private function ordered(Channel $channel, array $names): array
    {
        $registered = array_values(array_intersect($names, $this->remoteFiles->registeredNames($channel->id)));
        $new = array_values(array_diff($names, $registered));
        shuffle($new);

        return [...$new, ...$registered];
    }

    /** @return bool történt-e letöltés */
    private function fetchFile(Channel $channel, Transport $transport, string $name, ImportReport $report): bool
    {
        $file = $transport->stat($name);
        if (!$file->isIdentifiable()) {
            throw new RemoteFileException(
                'A kiszolgáló nem közli a fájl érvényes méretét és módosítási idejét, ezért a cseréje nem ismerhető fel. '
                . 'A fájl nem töltődik le.',
            );
        }
        if ($this->remoteFiles->isRegistered($channel->id, $file)) {
            // Az előző futás már átvette. Újra letöltve ismételt beküldésnek számítana, és újraindítaná a hibás fájlt.
            $this->remove($channel, $transport, $file);

            return false;
        }
        if ($channel->requiresStableSize && !$this->remoteFiles->wasSeenUnchanged($channel->id, $file)) {
            $this->remoteFiles->remember($channel->id, $file);

            return false;
        }

        $storedName = InboundStorage::newName();
        try {
            $transport->download($name, $this->storage->partialPath($storedName), $this->maxDownloadBytes);
            [$size, $sha256] = $this->storage->partialFingerprint($storedName);
            if ($size !== $file->sizeBytes) {
                $report->info('A fájl letöltés közben változott, a következő futás próbálja újra.', [
                    'channel' => $channel->code, 'file' => $name,
                ]);

                return true;
            }
            $this->register($channel, $file, $storedName, $size, $sha256, $report);
        } finally {
            $this->storage->discardPartial($storedName);
        }
        $this->remove($channel, $transport, $file);

        return true;
    }

    /** Csak a nyilvántartásba vett tartalom távolítható el; a közben kicserélt fájlt a következő futás tölti le. */
    private function remove(Channel $channel, Transport $transport, RemoteFile $file): void
    {
        try {
            if (!$transport->stat($file->name)->isUnchanged($file)) {
                return;
            }
            if ($channel->archivesRemotely) {
                $transport->archive($file->name, self::archivedName($file->name));
            } else {
                $transport->delete($file->name);
            }
        } catch (RemoteFileException $e) {
            throw new RemoteFileException(
                "Az átvett fájl nem távolítható el a távoli mappából, a következő futás próbálja újra. {$e->getMessage()}",
            );
        }
        $this->remoteFiles->forget($channel->id, $file->name);
    }

    /** Egyedi előtag és legfeljebb 255 bájt: a hosszú név vége elmarad. */
    private static function archivedName(string $name): string
    {
        return mb_strcut(gmdate('Ymd\THis') . '-' . bin2hex(random_bytes(4)) . "_{$name}", 0, 255, 'UTF-8');
    }

    private function register(
        Channel $channel,
        RemoteFile $file,
        string $storedName,
        int $size,
        string $sha256,
        ImportReport $report,
    ): void {
        $originalName = $file->name;
        if ($this->files->findBySha256($sha256) === null) {
            // A fájl előbb kerül a helyére, mint a rekordja: a rekord így soha nem mutat hiányzó fájlra.
            $this->storage->keepPartial($storedName, $storedName);
            try {
                $id = $this->transactions->run(function () use ($channel, $file, $storedName, $size, $sha256): int {
                    $this->remoteFiles->remember($channel->id, $file, $sha256);

                    return $this->files->add($channel->id, $file->name, $storedName, $size, $sha256);
                });
                $report->registered($id, $channel->code, $originalName);

                return;
            } catch (PDOException $e) {
                if (($e->errorInfo[1] ?? null) !== 1062) {
                    throw $e;
                }
                // Közben más vette nyilvántartásba ugyanezt a tartalmat.
                $this->storage->returnToPartial($storedName);
            }
        }
        $this->registerAgain($channel, $file, $storedName, $sha256, $report);
    }

    /** Ismert tartalom: új rekord nem jön létre, a teendőt az eredeti állapota adja (3.1, duplikációvédelem). */
    private function registerAgain(
        Channel $channel,
        RemoteFile $remoteFile,
        string $partialName,
        string $sha256,
        ImportReport $report,
    ): void {
        $originalName = $remoteFile->name;
        $known = $this->files->findBySha256($sha256)
            ?? throw new LogicException('Az ismert tartalmú fájl rekordja hiányzik.');
        if (in_array($known->status, [
            InboundFileStatus::Received,
            InboundFileStatus::Failed,
            InboundFileStatus::Rejected,
        ], true)) {
            // A véglegesítés előtt: utána megszakadva a következő futás már csak a távoli példányt törölné.
            $this->storage->keepPartial($partialName, $known->storedName);
        }
        $file = $this->transactions->run(function () use ($channel, $remoteFile, $originalName, $sha256): InboundFile {
            // Egy tranzakcióban az újraindítással: egy beküldés így egyszer indíthat újra, akkor is, ha nem törölhető.
            $this->remoteFiles->remember($channel->id, $remoteFile, $sha256);
            $id = $this->files->findBySha256($sha256)?->id
                ?? throw new LogicException('Az ismert tartalmú fájl rekordja hiányzik.');
            $file = $this->files->lock($id) ?? throw new LogicException("A(z) {$id} bejövő fájl nem létezik.");
            $received = ['channel_id' => $channel->id, 'original_name' => $originalName];
            if ($file->status === InboundFileStatus::Processed) {
                $this->audit->record(null, null, 'inbound_file.duplicate', 'inbound_file', $id, new: $received);
            } elseif ($file->status->canChangeTo(InboundFileStatus::Received)
                && $file->status !== InboundFileStatus::Processing
            ) {
                $this->files->changeStatus($file, InboundFileStatus::Received);
                $this->files->changeOrigin($id, $channel->id, $originalName);
                $this->audit->record(
                    null,
                    null,
                    'inbound_file.resubmit',
                    'inbound_file',
                    $id,
                    old: [
                        'status' => $file->status->value,
                        'channel_id' => $file->channelId,
                        'original_name' => $file->originalName,
                    ],
                    new: ['status' => InboundFileStatus::Received->value, ...$received],
                );
            }

            return $file;
        });

        $isRestarted = in_array($file->status, [InboundFileStatus::Failed, InboundFileStatus::Rejected], true);
        if ($isRestarted) {
            $report->registered($file->id, $channel->code, $originalName);
        } else {
            $report->duplicate($file->id, $channel->code, $originalName);
        }
    }
}
