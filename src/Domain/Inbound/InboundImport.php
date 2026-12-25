<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

use App\Core\Logger;
use App\Interface\Storage\InboundStorage;
use Throwable;

/**
 * A bejövő fájlok ütemezett folyamata: helyreállítás, a várakozó fájlok feldolgozása, majd csatornánként letöltés és
 * feldolgozás. A már letöltött fájl így nem vár a többi csatorna kiszolgálójára. Egy csatorna vagy fájl hibája a többit nem állítja meg. Egyszerre egy példány futhat, ezt a hívó zárja biztosítja.
 */
final readonly class InboundImport
{
    public function __construct(
        private ChannelRepository $channels,
        private InboundFileReceiver $receiver,
        private InboundFileProcessor $processor,
        private InboundFileRepository $files,
        private InboundStorage $storage,
        private Logger $logger,
    ) {
    }

    public function run(): ImportReport
    {
        $report = new ImportReport($this->logger);
        $this->guarded($report, [], function () use ($report): void {
            $this->storage->discardAllPartials();
            $this->processor->recover($report);
        });
        $tried = $this->processWaiting($report, []);
        foreach ($this->channels->activeInbound() as $channel) {
            $this->guarded($report, ['channel' => $channel->code], fn () => $this->receiver->fetch($channel, $report));
            $tried = $this->processWaiting($report, $tried);
        }

        return $report;
    }

    /**
     * Egy fájl futásonként egyszer kerül sorra: a várakozó ne fogyassza el egy futásban az összes próbálkozását.
     *
     * @param list<int> $tried
     * @return list<int> az ebben a futásban már sorra került fájlok
     */
    private function processWaiting(ImportReport $report, array $tried): array
    {
        $waiting = array_values(array_diff($this->files->idsByStatus(InboundFileStatus::Received), $tried));
        foreach ($waiting as $id) {
            $this->guarded(
                $report,
                ['file_id' => $id],
                fn () => $report->finished($id, $this->processor->process($id)),
            );
        }

        return [...$tried, ...$waiting];
    }

    /**
     * @param array<string, int|string|null> $context
     * @param callable(): void $work
     */
    private function guarded(ImportReport $report, array $context, callable $work): void
    {
        try {
            $work();
        } catch (Throwable $e) {
            // Csak az üzenet: a hívási verem titkot is tartalmazhat.
            $report->problem($e->getMessage(), [...$context, 'type' => $e::class]);
        }
    }
}
