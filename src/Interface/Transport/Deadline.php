<?php

declare(strict_types=1);

namespace App\Interface\Transport;

/** Egy csatorna futásonkénti időkerete. */
final readonly class Deadline
{
    private function __construct(private int $expiresAt)
    {
    }

    public static function after(int $seconds): self
    {
        return new self(hrtime(true) + $seconds * 1_000_000_000);
    }

    public function isExpired(): bool
    {
        return hrtime(true) >= $this->expiresAt;
    }

    public function hasAtLeast(int $seconds): bool
    {
        return $this->expiresAt - hrtime(true) >= $seconds * 1_000_000_000;
    }

    /** Egy művelet korlátja: a hátralévő idő, de legalább 1 másodperc, mert a 0 a cURL-nél korlátlan. */
    public function secondsAtMost(int $limit): int
    {
        return max(1, min($limit, intdiv($this->expiresAt - hrtime(true), 1_000_000_000)));
    }
}
