<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

use LogicException;

/** Egy cikk darabjainak elosztása a kolli azonos cikkű tételei között (spec-02, 3.4). */
final class ReceiptAllocation
{
    /**
     * A darabok a fájl sorrendjében töltik fel a tételeket; a hiány így az utolsókon, a többlet a legutolsón marad.
     *
     * @param list<NoticeLine> $lines azonosító szerint növekvő sorrendben
     * @return array<int, int> tétel → darab, a nullák nélkül
     */
    public static function distribute(array $lines, int $quantity): array
    {
        if ($lines === []) {
            throw new LogicException('Tétel nélkül a darabok nem oszthatók el.');
        }
        $parts = [];
        foreach ($lines as $line) {
            $part = min($quantity, max(0, $line->expected - $line->actual()));
            $parts[$line->id] = $part;
            $quantity -= $part;
        }
        $parts[array_key_last($parts)] += $quantity;

        return array_filter($parts);
    }

    /**
     * Egy átvétel téves darabjai az utolsó tételétől visszafelé.
     *
     * @param array<int, int> $parts tétel → darab, azonosító szerint növekvő sorrendben
     * @return array<int, int> tétel → darab, a nullák nélkül
     */
    public static function takeFromEnd(array $parts, int $quantity): array
    {
        $taken = [];
        foreach (array_reverse($parts, true) as $lineId => $part) {
            $taken[$lineId] = min($part, $quantity);
            $quantity -= $taken[$lineId];
        }
        if ($quantity !== 0) {
            throw new LogicException('Az átvétel elosztásánál több darab nem vonható vissza.');
        }

        return array_filter($taken);
    }
}
