<?php

declare(strict_types=1);

namespace App\Domain\Stock\Gateway;

/** A beérkeztetési modul valósítja meg. */
interface InboundGateway
{
    /** Van-e le nem zárt avizó, amely a cikket tartalmazza. */
    public function hasOpenNotice(int $ownerId, int $itemId): bool;
}
