<?php

declare(strict_types=1);

namespace App\Interface\Outbox;

use App\Core\Logger;
use App\Core\TransactionManager;
use App\Interface\Transport\Deadline;
use App\Interface\Transport\RemoteFileException;
use App\Interface\Transport\TransportException;
use App\Interface\Transport\TransportFactory;
use LogicException;
use Throwable;

/**
 * A kimenő sorok ütemezett küldése (spec-02, 3.9). Egyszerre egy példány futhat, ezt a hívó zárja biztosítja. Hálózati
 * művelet csak tranzakción kívül fut: a sor előbb SENDING állapotban véglegesül, az eredmény külön tranzakció.
 *
 * Ha a folyamat a feltöltés és a nyugtázás között szakad meg, a következő futás ugyanazt a tartalmat ugyanazon a néven
 * küldi újra, így a fogadó felismeri az ismétlést.
 */
final readonly class OutboxSender
{
    /** Kevesebb hátralévő idővel új küldés nem indul: a lejárat csak elvenne egy próbálkozást a sortól. */
    private const int MIN_SEND_SECONDS = 30;

    public function __construct(
        private TransactionManager $transactions,
        private OutboxRepository $messages,
        private TransportFactory $transports,
        private Logger $logger,
        private int $maxAttempts,
        /** Az első ismétlés várakozása; minden további próbálkozás után kétszereződik. */
        private int $retrySeconds,
        private int $maxRetrySeconds,
        /** Egy csatornán egy futásban. */
        private int $maxFiles,
        private int $maxSeconds,
    ) {
    }

    public function run(): OutboxReport
    {
        $report = new OutboxReport($this->logger);
        foreach ($this->messages->sendingIds() as $id) {
            $this->finish($id, 'A küldés megszakadt, az eredménye bizonytalan.', $report);
        }
        $this->messages->assignChannels();
        foreach ($this->messages->dueChannels() as $channel) {
            try {
                $this->sendChannel($channel, $report);
            } catch (Throwable $e) {
                // Csak az üzenet: a hívási verem titkot is tartalmazhat.
                $report->problem($e->getMessage(), ['channel' => $channel->code, 'type' => $e::class]);
            }
        }

        return $report;
    }

    private function sendChannel(OutboundChannel $channel, OutboxReport $report): void
    {
        $deadline = Deadline::after($this->maxSeconds);
        // Rövidebb beállított keretnél is maradjon idő küldésre.
        $minimum = min(self::MIN_SEND_SECONDS, intdiv($this->maxSeconds, 2));
        $transport = null;
        // Eggyel több, hogy a kimaradó sor is látszódjon.
        foreach ($this->messages->dueIds($channel->id, $this->maxFiles + 1) as $index => $id) {
            if ($index >= $this->maxFiles || $deadline->isExpired() || !$deadline->hasAtLeast($minimum)) {
                $report->limitReached($channel->code);

                return;
            }
            $message = $this->start($id);
            if ($message === null) {
                continue;
            }
            $error = null;
            $channelFailed = false;
            try {
                $transport ??= $this->transports->create($channel->transport, $deadline);
                $transport->upload($message->fileName, $message->content);
            } catch (TransportException $e) {
                $error = $e->getMessage();
                $channelFailed = !$e instanceof RemoteFileException;
            }
            if ($error === null) {
                $this->transactions->run(fn () => $this->messages->markSent($this->lockSending($id)));
                $report->sent($message, $channel->code);
            } else {
                $this->finish($id, $error, $report);
            }
            if ($channelFailed) {
                // A csatorna többi sora próbálkozás nélkül vár a következő futásra.
                return;
            }
        }
    }

    /** NULL: a sor közben már nem küldhető. */
    private function start(int $id): ?OutboxMessage
    {
        return $this->transactions->run(function () use ($id): ?OutboxMessage {
            $message = $this->messages->lock($id);
            if ($message?->status !== OutboxStatus::Pending) {
                return null;
            }
            $this->messages->start($message);

            return $this->messages->lock($id);
        });
    }

    /** Sikertelen vagy megszakadt küldés: növekvő várakozás, a korlát után végleges hiba. */
    private function finish(int $id, string $error, OutboxReport $report): void
    {
        [$message, $status] = $this->transactions->run(function () use ($id, $error): array {
            $message = $this->lockSending($id);
            if ($message->attemptCount >= $this->maxAttempts) {
                $this->messages->fail($message, $error);

                return [$message, OutboxStatus::Failed];
            }
            $this->messages->postpone($message, $this->delay($message->attemptCount), $error);

            return [$message, OutboxStatus::Pending];
        });
        $report->notSent($message, $status, $error);
    }

    private function delay(int $attempts): int
    {
        // 2^20 felett a szorzat már biztosan a korlát fölött van, a túlcsordulás viszont még messze.
        return min($this->maxRetrySeconds, $this->retrySeconds * 2 ** min($attempts - 1, 20));
    }

    private function lockSending(int $id): OutboxMessage
    {
        $message = $this->messages->lock($id);
        if ($message?->status !== OutboxStatus::Sending) {
            throw new LogicException("A(z) {$id} kimenő sor állapota küldés közben megváltozott.");
        }

        return $message;
    }
}
