<?php

declare(strict_types=1);

namespace App\Domain\Stock\Gateway;

/** A leltármodul valósítja meg. A folyamatban lévő számlálást a tárhely COUNTING állapota is jelzi. */
interface InventoryGateway
{
    /** Van-e le nem zárt leltár a cikkre vagy a megadott helyére. */
    public function hasOpenCount(int $ownerId, int $itemId, ?int $locationId): bool;
}
