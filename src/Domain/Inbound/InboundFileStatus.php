<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

/** Bejövő fájl állapotai és átmenetei (docs/spec-02-beerkeztetes.md, 4.1). */
enum InboundFileStatus: string
{
    case Received = 'RECEIVED';
    case Processing = 'PROCESSING';
    case Processed = 'PROCESSED';
    case Failed = 'FAILED';
    case Rejected = 'REJECTED';

    public function canChangeTo(self $target): bool
    {
        return match ($this) {
            self::Received => $target === self::Processing,
            self::Processing => in_array($target, [self::Processed, self::Failed, self::Received], true),
            self::Processed => false,
            self::Failed => in_array($target, [self::Received, self::Rejected], true),
            self::Rejected => $target === self::Received,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Received => 'feldolgozásra vár',
            self::Processing => 'feldolgozás alatt',
            self::Processed => 'feldolgozva',
            self::Failed => 'hibás',
            self::Rejected => 'elvetve',
        };
    }
}
