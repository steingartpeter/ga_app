<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

use App\Core\Logger;

/** Egy futás összesítése; minden bejegyzése a naplóba is bekerül. */
final class ImportReport
{
    public private(set) int $registered = 0;
    public private(set) int $duplicates = 0;
    public private(set) int $processed = 0;
    public private(set) int $failed = 0;
    public private(set) int $waiting = 0;
    /** Technikai hibák; a hibás tartalmú fájl nem ilyen, azt a felületi lista mutatja. */
    public private(set) int $problems = 0;

    public function __construct(private readonly Logger $logger)
    {
    }

    public function registered(int $fileId, string $channel, string $originalName): void
    {
        $this->registered++;
        $this->info('Fájl nyilvántartásba véve.', ['file_id' => $fileId, 'channel' => $channel, 'file' => $originalName]);
    }

    public function duplicate(int $fileId, string $channel, string $originalName): void
    {
        $this->duplicates++;
        $this->info('Már ismert tartalmú fájl érkezett.', [
            'file_id' => $fileId, 'channel' => $channel, 'file' => $originalName,
        ]);
    }

    public function finished(int $fileId, InboundFileStatus $status): void
    {
        match ($status) {
            InboundFileStatus::Processed => $this->processed++,
            InboundFileStatus::Failed => $this->failed++,
            default => $this->waiting++,
        };
        $this->info('Fájl feldolgozásának eredménye.', ['file_id' => $fileId, 'status' => $status->value]);
    }

    /** @param array<string, int|string|null> $context */
    public function info(string $message, array $context = []): void
    {
        $this->logger->info($message, $context);
    }

    /** Elért korlát: nem hiba, a maradék a következő futásban kerül sorra. @param array<string, int|string|null> $context */
    public function limitReached(string $message, array $context = []): void
    {
        $this->logger->warning($message, $context);
    }

    /** @param array<string, int|string|null> $context */
    public function problem(string $message, array $context = []): void
    {
        $this->problems++;
        $this->logger->error($message, $context);
    }
}
