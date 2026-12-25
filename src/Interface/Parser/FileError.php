<?php

declare(strict_types=1);

namespace App\Interface\Parser;

final readonly class FileError
{
    public ?string $receivedValue;

    public function __construct(
        public FileErrorCode $code,
        public string $message,
        /** NULL: az egész fájlra vonatkozik. */
        public ?int $lineNumber = null,
        public ?string $field = null,
        ?string $receivedValue = null,
        /** A sor kollijának beszállító-azonosítója, ha ismert; ebből derül ki, melyik tulajdonos láthatja a hibát. */
        public ?string $supplierCode = null,
    ) {
        $this->receivedValue = $receivedValue === null || self::looksLikeAmount($receivedValue) ? null : $receivedValue;
    }

    /**
     * Összeg és pénznem alakú szöveg, például 620.50EUR. A tételérték külön jogosultsággal olvasható, a hibalista nem,
     * és elcsúszott oszlopoknál az érték bármelyik mezőben megjelenhet.
     */
    public static function looksLikeAmount(string $value): bool
    {
        // A hibával megálló illesztés (false) is összegnek számít.
        return preg_match('~(?:\A|/)[\s+-]*\d[\d\s.,\']*+(?:\p{L}{3}(?!\p{L})|\p{Sc})~u', $value) !== 0;
    }
}
