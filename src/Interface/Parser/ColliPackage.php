<?php

declare(strict_types=1);

namespace App\Interface\Parser;

/** Kollifejléc („C” sor) a tételeivel. A NULL mező hibás volt a fájlban. */
final readonly class ColliPackage
{
    /** @param list<ColliLine> $lines a fájl sorrendjében */
    public function __construct(
        public int $lineNumber,
        public ?string $supplierCode,
        public ?string $invoiceNumber,
        /** ÉÉÉÉ-HH-NN. */
        public ?string $departedOn,
        public ?string $customerNumber,
        public ?string $shipmentNumber,
        public ?string $carrierName,
        public ?string $vehiclePlate,
        public ?string $packageNumber,
        public ?string $packageType,
        public ?int $sequenceNumber,
        public array $lines = [],
    ) {
    }

    /** @param list<ColliLine> $lines */
    public function withLines(array $lines): self
    {
        return new self(
            $this->lineNumber,
            $this->supplierCode,
            $this->invoiceNumber,
            $this->departedOn,
            $this->customerNumber,
            $this->shipmentNumber,
            $this->carrierName,
            $this->vehiclePlate,
            $this->packageNumber,
            $this->packageType,
            $this->sequenceNumber,
            $lines,
        );
    }
}
