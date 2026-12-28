<?php

declare(strict_types=1);

namespace App\Domain\Stock;

use App\Domain\Item\Item;
use App\Domain\Location\Location;
use App\Domain\Location\LocationRepository;
use App\Domain\Location\LocationType;
use LogicException;

/**
 * Hová kerül a kolliból kivett áru (spec-01, 3.2), a kipakolás képernyőjéhez. Nem zárol, ezért csak tájékoztat; a
 * szabályai a könyveléséi. A hívó a kolli láthatóságát már ellenőrizte.
 */
final readonly class ReceiptTargets
{
    private const int LOCATIONS = 10;

    public function __construct(
        private StockQueryRepository $queries,
        private StockReads $reads,
        private StockRules $rules,
        private LocationRepository $locations,
    ) {
    }

    /**
     * A beolvasott cikk célhelye ép és sérült állapotban.
     *
     * @param callable(): void $assertPackage a kolli és az avizó állapotának könyveléskori ellenőrzése
     * @return array{on_hold: bool, can_report_no_fit: bool, targets: array<string, array<string, mixed>>}
     */
    public function of(Item $item, bool $advised, callable $assertPackage): array
    {
        $context = $this->reads->item($item);
        $isOnHold = StockRules::isOnHold($item, $advised);
        $blocked = [
            'target_type' => LocationType::Blocked->value,
            'target' => null,
            'locations' => $this->usable($item, LocationType::Blocked),
            'obstacle' => Obstacle::of($assertPackage),
        ];

        return [
            'on_hold' => $isOnHold,
            'can_report_no_fit' => $context->assignment !== null
                && Obstacle::of(function () use ($context, $advised, $assertPackage): void {
                    $this->rules->assertReportable($context, $advised);
                    $assertPackage();
                }) === null,
            'targets' => [
                StockStatus::Available->value => $isOnHold ? $blocked : $this->intact($context, $assertPackage),
                StockStatus::Damaged->value => $blocked,
            ],
        ];
    }

    /**
     * A kolli cikkeinek standard helye, a mozgásuk akadálya és a kollihoz kötött legutóbbi jelzésük. A lekérdezések száma
     * nem függ a cikkekétől.
     *
     * @param list<array{item: Item, advised: bool}> $items
     * @return array<int, array<string, mixed>> cikk szerint
     */
    public function ofPackage(int $packageId, array $items): array
    {
        $contexts = $this->reads->items(array_column($items, 'item'));
        $standard = $this->queries->standardLocations(array_keys($contexts));
        $reports = [];
        foreach ($this->queries->reportsOfPackage($packageId) as $report) {
            // Időrendben jönnek, így a legutóbbi marad meg.
            $reports[$report['item_id']] = array_diff_key($report, ['item_id' => 1]);
        }
        $result = [];
        foreach ($items as ['item' => $item, 'advised' => $advised]) {
            $isOnHold = StockRules::isOnHold($item, $advised);
            $result[$item->id] = [
                'on_hold' => $isOnHold,
                'standard_location' => $standard[$item->id] ?? null,
                'no_fit_report' => $reports[$item->id] ?? null,
                // A visszatartott áru zárolt helyre kerül, azt a cikk szünetelése nem érinti.
                'obstacle' => $isOnHold ? null : Obstacle::of(fn () => $this->rules->assertMovable($contexts[$item->id])),
            ];
        }

        return $result;
    }

    /** @param callable(): void $assertPackage @return array<string, mixed> */
    private function intact(ItemContext $context, callable $assertPackage): array
    {
        $standardId = $context->assignment?->locationId;
        $standard = $standardId === null ? null : $this->locations->find($standardId)
            ?? throw new LogicException("A(z) {$standardId} tárhely nem létezik.");

        return [
            'target_type' => ($standard === null ? LocationType::NewPart : LocationType::Storage)->value,
            'target' => $standard?->barcode,
            'locations' => $standard === null ? $this->usable($context->item, LocationType::NewPart) : [],
            'obstacle' => Obstacle::of(function () use ($context, $standard, $assertPackage): void {
                if ($standard === null) {
                    $this->rules->assertMovable($context);
                } else {
                    $this->rules->assertReceiptTarget($context, $standard, StockStatus::Available);
                }
                $assertPackage();
            }),
        ];
    }

    /** @return list<string> a cikkhez most használható, összerendelés nélküli helyek vonalkódja */
    private function usable(Item $item, LocationType $type): array
    {
        $usable = [];
        foreach ($this->queries->unassignedCandidates($type, $item->ownerId, $item->id, self::LOCATIONS) as $row) {
            $location = Location::fromRow($row);
            if (Obstacle::of(fn () => $this->rules->assertUnassignedTarget($location, $type, $item)) === null) {
                $usable[] = $location->barcode;
            }
        }

        return $usable;
    }
}
