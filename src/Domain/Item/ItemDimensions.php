<?php

declare(strict_types=1);

namespace App\Domain\Item;

use App\Domain\Shared\Input;

/** Egy darab mérete milliméterben és súlya grammban. */
final readonly class ItemDimensions
{
    public function __construct(
        public int $lengthMm,
        public int $widthMm,
        public int $heightMm,
        public int $weightG,
    ) {
        Input::assertPositive($lengthMm, 'Hosszúság (mm)');
        Input::assertPositive($widthMm, 'Szélesség (mm)');
        Input::assertPositive($heightMm, 'Magasság (mm)');
        Input::assertPositive($weightG, 'Súly (g)');
    }

    /** @return array<string, int> az items tábla oszlopai szerint */
    public function toArray(): array
    {
        return [
            'length_mm' => $this->lengthMm,
            'width_mm' => $this->widthMm,
            'height_mm' => $this->heightMm,
            'weight_g' => $this->weightG,
        ];
    }
}
