<?php

declare(strict_types=1);

namespace App\Interface\Parser;

/**
 * Kolli lista értelmezése (docs/spec-02-beerkeztetes.md, 3.2). Adatbázist és fájlrendszert nem használ.
 *
 * Pontosvesszővel tagolt sorok, fejlécsor és idézőjel nélkül; minden sort pontosvessző zár, ezért a sor közepén
 * megszakadt fájl is felismerhető. A sor típusát a záró jelölés első betűje adja: „C” kollifejléc, „D” kollitétel.
 */
final readonly class ColliListParser
{
    private const string BOM = "\u{FEFF}";

    /** Az utolsó mező a sor jelölése. */
    private const array FIELD_COUNTS = ['C' => 9, 'D' => 10];

    public function __construct(
        private int $maxBytes = 5 * 1024 * 1024,
        private int $maxLines = 2000,
    ) {
    }

    public function parse(string $content): ColliList
    {
        if (strlen($content) > $this->maxBytes) {
            return self::unreadable(
                FileErrorCode::FileTooLarge,
                "A fájl nagyobb a megengedett legnagyobb méretnél ({$this->maxBytes} bájt).",
            );
        }
        if (!mb_check_encoding($content, 'UTF-8')) {
            return self::unreadable(FileErrorCode::EncodingInvalid, 'A fájl kódolása hibás: ASCII vagy UTF-8 az elvárt.');
        }
        $content = rtrim(str_starts_with($content, self::BOM) ? substr($content, strlen(self::BOM)) : $content, "\r\n");
        if (trim($content) === '') {
            return self::unreadable(FileErrorCode::FileEmpty, 'A fájl üres.');
        }
        if (substr_count($content, "\n") >= $this->maxLines) {
            return self::unreadable(
                FileErrorCode::TooManyLines,
                "A fájl a megengedettnél több sort tartalmaz (legfeljebb {$this->maxLines}).",
            );
        }

        $rows = [];
        $errors = [];
        foreach (explode("\n", $content) as $index => $line) {
            $row = self::split($index + 1, str_ends_with($line, "\r") ? substr($line, 0, -1) : $line);
            if ($row instanceof FileError) {
                $errors[] = $row;
            } else {
                $rows[$index + 1] = $row;
            }
        }

        return $errors !== [] ? new ColliList([], $errors) : self::build($rows);
    }

    private static function unreadable(FileErrorCode $code, string $message): ColliList
    {
        return new ColliList([], [new FileError($code, $message)]);
    }

    /** @return list<string>|FileError a mezők a jelöléssel együtt */
    private static function split(int $number, string $line): array|FileError
    {
        if (!str_ends_with($line, ';')) {
            return new FileError(FileErrorCode::FieldCount, 'A sort nem pontosvessző zárja, a fájl hiányos lehet.', $number);
        }
        // Felbontás előtt: egy csak pontosvesszőkből álló, 5 MB-os sor több millió elemű tömb lenne.
        $count = substr_count($line, ';');
        if ($count > max(self::FIELD_COUNTS)) {
            return new FileError(FileErrorCode::FieldCount, "A mezők száma hibás: {$count} mező érkezett.", $number);
        }
        $fields = explode(';', $line);
        array_pop($fields);
        $type = substr($fields[array_key_last($fields)], 0, 1);
        $expected = self::FIELD_COUNTS[$type] ?? null;
        if ($expected === null) {
            return new FileError(
                FileErrorCode::LineTypeUnknown,
                'A sor típusa nem ismerhető fel: az utolsó mező „C” vagy „D” betűvel kezdődhet.',
                $number,
            );
        }
        if (count($fields) !== $expected) {
            return new FileError(
                FileErrorCode::FieldCount,
                "A mezők száma hibás: a „{$type}” sorban {$expected} mező az elvárt, " . count($fields) . ' érkezett.',
                $number,
            );
        }

        return $fields;
    }

    /** @param non-empty-array<int, list<string>> $rows sorszám szerint */
    private static function build(array $rows): ColliList
    {
        $errors = [];
        $packages = [];
        $lines = [];
        $current = null;
        foreach ($rows as $number => $fields) {
            $reader = new ColliRowReader($number, $fields, $current?->supplierCode);
            if ($reader->isPackage()) {
                $packages[] = $current = $reader->package();
                $lines[] = [];
            } else {
                $line = $reader->line();
                if ($current === null) {
                    $reader->error(FileErrorCode::LineWithoutPackage, 'A kollitétel előtt nem áll kollifejléc.');
                } else {
                    self::checkLine($line, $current, $reader);
                    $lines[array_key_last($lines)][] = $line;
                }
            }
            array_push($errors, ...$reader->errors());
        }
        foreach ($packages as $index => $package) {
            $packages[$index] = $package->withLines($lines[$index]);
        }
        array_push($errors, ...self::checkPackages($packages));
        usort($errors, static fn (FileError $a, FileError $b): int => $a->lineNumber <=> $b->lineNumber);

        return new ColliList($packages, $errors);
    }

    /** A tétel a saját kollija fejléce után áll. Hibás (NULL) mezőt nem hasonlít, azt már jelezte az olvasó. */
    private static function checkLine(ColliLine $line, ColliPackage $package, ColliRowReader $reader): void
    {
        $differs = static fn (int|string|null $a, int|string|null $b): bool => $a !== null && $b !== null && $a !== $b;

        if ($differs($line->packageNumber, $package->packageNumber)) {
            $reader->error(
                FileErrorCode::PackageMismatch,
                'A tétel kolliazonosítója eltér a megelőző kollifejlécétől.',
                'package_number',
                $line->packageNumber,
            );
        }
        if ($differs($line->sequenceNumber, $package->sequenceNumber)) {
            $reader->error(
                FileErrorCode::PackageMismatch,
                'A tétel kollisorszáma eltér a megelőző kollifejlécétől.',
                'marker',
                "D{$line->sequenceNumber}",
            );
        }
        if ($differs($line->invoiceNumber, $package->invoiceNumber)) {
            $reader->error(
                FileErrorCode::InvoiceMismatch,
                'A tétel számlaszáma eltér a kollifejléc számlaszámától.',
                'invoice_number',
                $line->invoiceNumber,
            );
        }
    }

    /**
     * @param list<ColliPackage> $packages
     * @return list<FileError>
     */
    private static function checkPackages(array $packages): array
    {
        $errors = [];
        $error = static function (
            FileErrorCode $code,
            string $message,
            ColliPackage $package,
            ?int $line = null,
            ?string $field = null,
            ?string $value = null,
        ) use (&$errors): void {
            $errors[] = new FileError($code, $message, $line ?? $package->lineNumber, $field, $value, $package->supplierCode);
        };
        // Az üzenetet a sor tulajdonosa is olvashatja, ezért más beszállító sorát és adatát nem idézheti.
        $isSameSupplier = static fn (ColliPackage $first, ColliPackage $second): bool
            => $first->supplierCode !== null && $first->supplierCode === $second->supplierCode;

        $packageOwners = [];
        $shipments = [];
        $invoiceShipments = [];
        foreach ($packages as $package) {
            if ($package->lines === []) {
                $error(FileErrorCode::PackageEmpty, 'A kollifejléchez nem tartozik kollitétel.', $package);
            }

            $number = $package->packageNumber;
            if ($number !== null) {
                if (isset($packageOwners[$number])) {
                    $error(
                        FileErrorCode::PackageDuplicate,
                        $isSameSupplier($packageOwners[$number], $package)
                            ? "A kolliazonosító már szerepel a fájlban, a(z) {$packageOwners[$number]->lineNumber}. sorban."
                            : 'A kolliazonosító a fájl egy másik kollijánál is szerepel.',
                        $package,
                        field: 'package_number',
                        value: $number,
                    );
                }
                $packageOwners[$number] ??= $package;
            }

            if ($package->shipmentNumber !== null) {
                $first = $shipments[$package->shipmentNumber] ??= $package;
                $compared = [
                    'carrier_name' => [$first->carrierName, $package->carrierName],
                    'vehicle_plate' => [$first->vehiclePlate, $package->vehiclePlate],
                    'departed_on' => [$first->departedOn, $package->departedOn],
                ];
                foreach ($compared as $field => [$expected, $received]) {
                    if ($expected !== null && $received !== null && $expected !== $received) {
                        $error(
                            FileErrorCode::ShipmentInconsistent,
                            $isSameSupplier($first, $package) && !FileError::looksLikeAmount($expected)
                                ? "Azonos szállítmánynál eltérő adat: a(z) {$first->lineNumber}. sorban „{$expected}” áll."
                                : 'Azonos szállítmánynál eltérő adat: a fájl egy másik kollijánál más érték áll.',
                            $package,
                            field: $field,
                            value: $received,
                        );
                    }
                }
            }

            // Egy számla egy kamionon érkezik; a másik szállítmányba kerülő sor a számla ismétlése lenne.
            if ($package->invoiceNumber !== null && $package->supplierCode !== null && $package->shipmentNumber !== null) {
                $first = $invoiceShipments["{$package->supplierCode};{$package->invoiceNumber}"] ??= $package;
                if ($first->shipmentNumber !== $package->shipmentNumber) {
                    $error(
                        FileErrorCode::InvoiceDuplicate,
                        "A számla a fájl másik szállítmányában is szerepel, a(z) {$first->lineNumber}. sorban.",
                        $package,
                        field: 'invoice_number',
                        value: $package->invoiceNumber,
                    );
                }
            }

            $purchaseLines = [];
            foreach ($package->lines as $line) {
                if ($line->purchaseOrderNumber === null || $line->purchaseOrderLine === null) {
                    continue;
                }
                // A mező pontosvesszőt nem tartalmazhat, ezért az összefűzés egyértelmű.
                $key = "{$line->purchaseOrderNumber};{$line->purchaseOrderLine}";
                if (isset($purchaseLines[$key])) {
                    $error(
                        FileErrorCode::PurchaseLineDuplicate,
                        "A beszerzési tétel már szerepel a kolliban, a(z) {$purchaseLines[$key]}. sorban.",
                        $package,
                        $line->lineNumber,
                        'purchase_order_line',
                        "{$line->purchaseOrderNumber}/{$line->purchaseOrderLine}",
                    );
                }
                $purchaseLines[$key] ??= $line->lineNumber;
            }
        }

        return $errors;
    }
}
