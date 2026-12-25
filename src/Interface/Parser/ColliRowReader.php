<?php

declare(strict_types=1);

namespace App\Interface\Parser;

use App\Domain\Shared\DomainException;
use App\Domain\Shared\Input;

/** Egy sor mezőinek típusos olvasása; a hibás mező értéke NULL, a hibák gyűlnek. A mezők számát a hívó ellenőrizte. */
final class ColliRowReader
{
    private const string MAX_QUANTITY = '2147483647';

    /** @var list<FileError> */
    private array $errors = [];
    private readonly string $marker;

    /**
     * @param list<string> $fields
     * @param string|null $supplierCode kollitételnél a megelőző fejlécé
     */
    public function __construct(
        private readonly int $number,
        private readonly array $fields,
        private ?string $supplierCode,
    ) {
        $this->marker = $fields[array_key_last($fields)];
    }

    public function isPackage(): bool
    {
        return $this->marker[0] === 'C';
    }

    /** @return list<FileError> */
    public function errors(): array
    {
        return $this->errors;
    }

    public function error(FileErrorCode $code, string $message, ?string $field = null, ?string $value = null): void
    {
        $this->errors[] = new FileError($code, $message, $this->number, $field, $value, $this->supplierCode);
    }

    public function package(): ColliPackage
    {
        // Elsőként: a sor további hibái már ehhez a beszállítóhoz tartoznak.
        $this->supplierCode = null;
        $this->supplierCode = $this->text(0, 'supplier_code', 'Beszállító azonosítója');
        [$invoiceNumber, $departedOn] = $this->invoiceAndDate();

        return new ColliPackage(
            $this->number,
            $this->supplierCode,
            $invoiceNumber,
            $departedOn,
            $this->text(2, 'customer_number', 'Vevő azonosítója'),
            $this->text(3, 'shipment_number', 'Szállítmány azonosítója'),
            $this->text(4, 'carrier_name', 'Szállító cég neve', 190),
            $this->text(5, 'vehicle_plate', 'Jármű rendszáma', 32),
            $this->text(6, 'package_number', 'Kolli azonosítója'),
            $this->text(7, 'package_type', 'Kolli típusa'),
            $this->sequenceNumber(),
        );
    }

    public function line(): ColliLine
    {
        [$amount, $currency] = $this->value();

        return new ColliLine(
            $this->number,
            $this->text(0, 'customer_number', 'Vevő azonosítója'),
            $this->text(1, 'invoice_number', 'Számla száma'),
            $this->checked(2, 'item_number', Input::itemNumber(...)),
            // Nem tárolt, tájékoztató adat: az üres megnevezés nem hiba.
            trim($this->fields[3]) === '' ? null : $this->text(3, 'item_name', 'Megnevezés', 500),
            $this->quantity(),
            $amount,
            $currency,
            $this->text(6, 'purchase_order_number', 'Beszerzési dokumentum azonosítója'),
            $this->text(7, 'purchase_order_line', 'Beszerzési dokumentum tétele', 32),
            $this->text(8, 'package_number', 'Kolli azonosítója'),
            $this->sequenceNumber(),
        );
    }

    private function text(int $index, string $field, string $label, int $maxLength = 64): ?string
    {
        return $this->checked($index, $field, static fn (string $value): string => Input::text($value, $label, $maxLength));
    }

    /** @param callable(string): string $check */
    private function checked(int $index, string $field, callable $check): ?string
    {
        try {
            return $check($this->fields[$index]);
        } catch (DomainException $e) {
            $this->error(FileErrorCode::FieldInvalid, $e->getMessage(), $field, $this->fields[$index]);

            return null;
        }
    }

    /** @return array{?string, ?string} számlaszám és a szállítás kezdőnapja */
    private function invoiceAndDate(): array
    {
        $value = $this->fields[1];
        if (preg_match('/\A(.*\S)(\d{4})(\d{2})(\d{2})\z/su', $value, $match) !== 1
            || (int) $match[2] < 2000
            || !checkdate((int) $match[3], (int) $match[4], (int) $match[2])
        ) {
            $this->error(
                FileErrorCode::FieldInvalid,
                'A számlaszám és a szállítás kezdőnapja hibás: a mező végén érvényes, ÉÉÉÉHHNN alakú dátum az elvárt.',
                'departed_on',
                $value,
            );

            return [null, null];
        }

        try {
            return [Input::text($match[1], 'Számla száma'), "{$match[2]}-{$match[3]}-{$match[4]}"];
        } catch (DomainException $e) {
            $this->error(FileErrorCode::FieldInvalid, $e->getMessage(), 'invoice_number', $value);

            return [null, "{$match[2]}-{$match[3]}-{$match[4]}"];
        }
    }

    private function quantity(): ?int
    {
        $value = $this->fields[4];
        $digits = ltrim($value, '0');
        if (preg_match('/\A\d+\z/', $value) !== 1
            || $digits === ''
            || strlen($digits) > strlen(self::MAX_QUANTITY)
            || (strlen($digits) === strlen(self::MAX_QUANTITY) && strcmp($digits, self::MAX_QUANTITY) > 0)
        ) {
            $this->error(
                FileErrorCode::FieldInvalid,
                'A darabszám csak számjegyekből állhat, 1 és ' . self::MAX_QUANTITY . ' között.',
                'quantity',
                $value,
            );

            return null;
        }

        return (int) $digits;
    }

    /** @return array{?string, ?string} összeg két tizedessel és pénznem */
    private function value(): array
    {
        // 13 egész számjegy: ennyit tárol a DECIMAL(15,2).
        if (preg_match('/\A0*(\d{1,13})(?:[.,](\d{1,2}))?([A-Z]{3})\z/', $this->fields[5], $match) !== 1) {
            // A kapott érték szándékosan kimarad: a tételérték külön jogosultsággal olvasható, a hibalista nem.
            $this->error(
                FileErrorCode::FieldInvalid,
                'A tétel értéke hibás: legfeljebb két tizedesjegyű összeg és utána, egybeírva a pénznem az elvárt, '
                . 'például 620.50EUR.',
                'value',
            );

            return [null, null];
        }

        return ["{$match[1]}." . str_pad($match[2], 2, '0'), $match[3]];
    }

    private function sequenceNumber(): ?int
    {
        if (preg_match('/\A[CD](\d{1,9})\z/', $this->marker, $match) !== 1 || (int) $match[1] === 0) {
            $this->error(
                FileErrorCode::FieldInvalid,
                'A sor jelölése hibás: „C” vagy „D” és utána a kolli sorszáma az elvárt, például C001.',
                'marker',
                $this->marker,
            );

            return null;
        }

        return (int) $match[1];
    }
}
