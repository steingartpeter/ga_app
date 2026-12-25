<?php

declare(strict_types=1);

namespace App\Domain\Stock\Gateway;

/** A beérkeztetési modul valósítja meg. */
interface InboundGateway
{
    /** Van-e le nem zárt avizó, amely a cikket tartalmazza. */
    public function hasOpenNotice(int $ownerId, int $itemId): bool;

    /** @return list<string> a nyitott avizók szállítmányazonosítói a hibaüzenethez, legfeljebb öt */
    public function openNoticeNumbers(int $ownerId, int $itemId): array;
}
