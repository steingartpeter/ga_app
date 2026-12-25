<?php

declare(strict_types=1);

namespace App\Interface\Outbox;

use App\Core\Logger;

/** Egy küldési futás összesítése; minden bejegyzése a naplóba is bekerül. */
final class OutboxReport
{
    public private(set) int $sent = 0;
    /** Sikertelen, később ismétlődő küldések. */
    public private(set) int $postponed = 0;
    /** A próbálkozási korlátot elért, kézi újraindításra váró küldések. */
    public private(set) int $failed = 0;
    /** Technikai hibák, amelyek nem egy küldéshez tartoznak. */
    public private(set) int $problems = 0;

    public function __construct(private readonly Logger $logger)
    {
    }

    public function sent(OutboxMessage $message, string $channel): void
    {
        $this->sent++;
        $this->logger->info('Fájl elküldve.', [
            'message_id' => $message->id, 'channel' => $channel, 'file' => $message->fileName,
        ]);
    }

    public function notSent(OutboxMessage $message, OutboxStatus $status, string $error): void
    {
        $context = [
            'message_id' => $message->id, 'file' => $message->fileName, 'attempt' => $message->attemptCount,
            'error' => $error,
        ];
        if ($status === OutboxStatus::Failed) {
            $this->failed++;
            $this->logger->error('A küldés végleg sikertelen, kézi újraindításra vár.', $context);
        } else {
            $this->postponed++;
            $this->logger->warning('A küldés sikertelen, később ismétlődik.', $context);
        }
    }

    public function limitReached(string $channel): void
    {
        $this->logger->warning('A csatorna elérte a futásonkénti korlátját, a maradék a következő futásban megy.', [
            'channel' => $channel,
        ]);
    }

    /** @param array<string, int|string|null> $context */
    public function problem(string $message, array $context = []): void
    {
        $this->problems++;
        $this->logger->error($message, $context);
    }
}
