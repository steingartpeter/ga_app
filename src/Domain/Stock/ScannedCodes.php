<?php

declare(strict_types=1);

namespace App\Domain\Stock;

use App\Domain\Item\ItemRepository;
use App\Domain\Location\Location;
use App\Domain\Location\LocationRepository;
use App\Domain\Location\LocationType;
use App\Domain\Shared\ConflictException;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\NotFoundException;
use App\Domain\User\Actor;

/** A szkennelt hely és cikk feloldása; a könyvelés és a lekérdezések közös szabálya. A kódok már egységesítettek. */
final readonly class ScannedCodes
{
    public function __construct(private LocationRepository $locations, private ItemRepository $items)
    {
    }

    public function location(Actor $actor, string $barcode): Location
    {
        $location = $this->locations->findByBarcode($barcode);
        if ($location === null || ($location->ownerId !== null && !$actor->canSeeOwner($location->ownerId))) {
            throw new NotFoundException(ErrorCode::LocationNotFound, 'A tárhely nem található.');
        }

        return $location;
    }

    /**
     * A szkennelt forráshely és annak tulajdonosa. A tulajdonost a hely adja, nem a cikkszkennelés.
     *
     * @return array{Location, int}
     */
    public function source(Actor $actor, string $barcode, LocationType ...$types): array
    {
        $location = $this->location($actor, $barcode);
        StockRules::assertType($location, ...$types);

        return [
            $location,
            $location->ownerId ?? throw new ConflictException(
                ErrorCode::InsufficientStock,
                "A(z) {$location->barcode} tárhely üres.",
                ['location' => $location->barcode, 'free' => 0],
            ),
        ];
    }

    /** Az áthelyezendő cikk szkennelése; az ismeretlen kód is rossz cikk. */
    public function assertTransferItem(int $ownerId, int $itemId, string $code): void
    {
        if (!in_array($itemId, $this->items->idsByCode($ownerId, $code), true)) {
            throw new ConflictException(ErrorCode::WrongItem, 'Nem ez az áthelyezendő cikk.');
        }
    }

    public function itemId(int $ownerId, string $code): int
    {
        $ids = $this->items->idsByCode($ownerId, $code);
        if (count($ids) > 1) {
            throw PackageItemFinder::ambiguous();
        }

        return $ids[0] ?? throw new NotFoundException(ErrorCode::ItemNotFound, 'A cikk nem található.');
    }
}
