<?php

declare(strict_types=1);

namespace App\Interface\Transport;

/** Egy távoli fájl pillanatnyi adatai. A NULL érték azt jelenti, hogy a kiszolgáló nem közölte. */
final readonly class RemoteFile
{
    public function __construct(
        public string $name,
        public ?int $sizeBytes,
        /** Unix-időbélyeg. */
        public ?int $modifiedAt,
    ) {
    }

    /** A DATETIME oszlopban is tárolható adatok; nélkülük a fájl cseréje nem ismerhető fel. */
    public function isIdentifiable(): bool
    {
        return $this->sizeBytes !== null && $this->sizeBytes >= 0
            && $this->modifiedAt !== null && $this->modifiedAt >= 0 && $this->modifiedAt <= 253_402_300_799;
    }

    /** Hiányos adatokból a változatlanság nem állapítható meg, ezért az ilyen fájl megváltozottnak számít. */
    public function isUnchanged(self $later): bool
    {
        return $this->isIdentifiable()
            && $this->name === $later->name
            && $this->sizeBytes === $later->sizeBytes
            && $this->modifiedAt === $later->modifiedAt;
    }
}
