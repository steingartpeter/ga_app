<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

/** Avizó állapotai és átmenetei (docs/spec-02-beerkeztetes.md, 4.2). */
enum NoticeStatus: string
{
    case Announced = 'ANNOUNCED';
    case Receiving = 'RECEIVING';
    case Discrepancy = 'DISCREPANCY';
    case Closed = 'CLOSED';
    case Cancelled = 'CANCELLED';

    /**
     * A RECEIVING → CANCELLED csak kézi avizónál, a RECEIVING → ANNOUNCED csak az utolsó átvett kolli visszavonásakor
     * szabályos; ezt a hívó ellenőrzi.
     */
    public function canChangeTo(self $target): bool
    {
        return match ($this) {
            self::Announced => in_array($target, [self::Receiving, self::Cancelled, self::Closed], true),
            self::Receiving => in_array($target, [self::Announced, self::Closed, self::Discrepancy, self::Cancelled], true),
            self::Discrepancy => in_array($target, [self::Receiving, self::Closed], true),
            self::Closed, self::Cancelled => false,
        };
    }

    public function isFinal(): bool
    {
        return $this === self::Closed || $this === self::Cancelled;
    }

    /** A meg nem engedett művelet oka, a felhasználónak. */
    public function explanation(): string
    {
        return match ($this) {
            self::Announced => 'A szállítmány átvétele még nem kezdődött meg.',
            self::Receiving => 'A szállítmány átvétele folyamatban van.',
            self::Discrepancy => 'A szállítmány átvétele már befejeződött, az eltérés lezárására vár.',
            self::Closed => 'A szállítmány átvétele már befejeződött, az avizó lezárult.',
            self::Cancelled => 'A szállítmányt visszavonták.',
        };
    }
}
