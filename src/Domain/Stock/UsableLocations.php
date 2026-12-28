<?php

declare(strict_types=1);

namespace App\Domain\Stock;

use App\Domain\Item\Item;
use App\Domain\Location\Location;
use App\Domain\Location\LocationType;

/**
 * Egy cikkhez most használható, összerendelés nélküli helyek (NEW_PART, BLOCKED) a kipakoláshoz és a zároláshoz.
 * Nem zárol, ezért csak tájékoztat; a döntés a könyvelés szabályáé.
 */
final readonly class UsableLocations
{
    private const int LIMIT = 10;

    public function __construct(private StockQueryRepository $queries, private StockRules $rules)
    {
    }

    /** @return list<string> vonalkódok, elöl az, ahol a cikk már áll */
    public function for(Item $item, LocationType $type): array
    {
        $usable = [];
        foreach ($this->queries->unassignedCandidates($type, $item->ownerId, $item->id, self::LIMIT) as $row) {
            $location = Location::fromRow($row);
            if (Obstacle::of(fn () => $this->rules->assertUnassignedTarget($location, $type, $item)) === null) {
                $usable[] = $location->barcode;
            }
        }

        return $usable;
    }
}
