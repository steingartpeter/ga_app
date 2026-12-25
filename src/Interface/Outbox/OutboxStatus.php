<?php

declare(strict_types=1);

namespace App\Interface\Outbox;

/** Kimenő sor állapotai és átmenetei (docs/spec-02-beerkeztetes.md, 4.3). */
enum OutboxStatus: string
{
    case Pending = 'PENDING';
    case Sending = 'SENDING';
    case Sent = 'SENT';
    case Failed = 'FAILED';

    public function canChangeTo(self $target): bool
    {
        return match ($this) {
            self::Pending => $target === self::Sending,
            self::Sending => in_array($target, [self::Sent, self::Pending, self::Failed], true),
            self::Failed => $target === self::Pending,
            self::Sent => false,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'küldésre vár',
            self::Sending => 'küldés alatt',
            self::Sent => 'elküldve',
            self::Failed => 'sikertelen',
        };
    }
}
