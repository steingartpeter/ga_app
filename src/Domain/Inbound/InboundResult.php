<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

/** Egy beérkeztetési művelet eredménye; ismételt kérésnél pontosan az eredeti olvasható vissza. */
final readonly class InboundResult
{
    /** @param array<int, NoticeStatus> $notices az érintett, a hívó számára látható avizók állapota a művelet után */
    public function __construct(
        public int $shipmentId,
        public array $notices,
        /** @var list<int> a felvett vagy érintett kollik */
        public array $packageIds = [],
        public ?int $lineId = null,
        public ?int $unknownGoodsId = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'shipment_id' => $this->shipmentId,
            'notices' => array_map(
                static fn (int $id, NoticeStatus $status): array => ['id' => $id, 'status' => $status->value],
                array_keys($this->notices),
                $this->notices,
            ),
            'package_ids' => $this->packageIds,
            'line_id' => $this->lineId,
            'unknown_goods_id' => $this->unknownGoodsId,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            $data['shipment_id'],
            array_map(NoticeStatus::from(...), array_column($data['notices'], 'status', 'id')),
            $data['package_ids'],
            $data['line_id'],
            $data['unknown_goods_id'],
        );
    }
}
