<?php

declare(strict_types=1);

namespace App\Domain\Stock;

use App\Domain\Item\ItemRepository;
use App\Domain\Shared\ConflictException;
use App\Domain\Shared\ErrorCode;
use App\Domain\Stock\Gateway\InboundGateway;

/**
 * A szkennelt kód feloldása a kolli cikkei között (spec-02, 3.6): a törzs másik cikkének azonos kódja nem számít. A
 * készletre vétel és a beolvasott cikket megjelenítő lekérdezés közös szabálya, ezért nem térhetnek el.
 */
final readonly class PackageItemFinder
{
    public function __construct(private ItemRepository $items, private InboundGateway $inbound)
    {
    }

    /**
     * A kolliban nem szereplő, de létező cikk azonosítóját is visszaadja: azt a hívó utasítja el, készletre vételnél az
     * InboundGateway::lockForReceipt(), az avizó állapota után.
     *
     * @param string $code az Input::text() által egységesített kód
     */
    public function itemId(int $ownerId, int $packageId, string $code): int
    {
        $ids = $this->items->idsByCode($ownerId, $code);
        if ($ids === []) {
            throw self::notOnNotice(['known_item' => false]);
        }
        $onPackage = $this->inbound->itemsOnPackage($packageId, $ids);
        if (count($onPackage) > 1) {
            throw self::ambiguous();
        }

        return $onPackage[0] ?? $ids[0];
    }

    /** @param array<string, mixed> $details a known_item különbözteti meg az ismeretlen cikket, mert a teendő eltér */
    public static function notOnNotice(array $details): ConflictException
    {
        return new ConflictException(ErrorCode::ItemNotOnNotice, 'A cikk nem szerepel az avizón.', $details);
    }

    public static function ambiguous(): ConflictException
    {
        return new ConflictException(
            ErrorCode::ItemAmbiguous,
            'A kód az egyik cikk vonalkódja és egy másik cikkszáma is. Jelezze az adminisztrátornak.',
        );
    }
}
