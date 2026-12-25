<?php

declare(strict_types=1);

use App\Interface\Parser\ColliList;
use App\Interface\Parser\ColliListParser;
use App\Interface\Parser\FileError;
use Tests\Support\Assert;
use Tests\Support\Inbox;
use Tests\Support\Suite;

/* A kolli lista értelmezője (spec-02, 3.2). Minden adat kitalált. */
return static function (Suite $suite): void {
    $parse = static fn (string $content): ColliList => (new ColliListParser())->parse($content);
    /** @return list<string> sor:mező:kód */
    $codes = static fn (ColliList $list): array => array_map(
        static fn (FileError $e): string => ($e->lineNumber ?? '-') . ':' . ($e->field ?? '-') . ':' . $e->code->value,
        $list->errors,
    );
    $row = static fn (string ...$fields): string => implode(';', $fields) . ";\r\n";
    $sample = Inbox::fixture();

    $suite->unit('Kolli lista: a specifikáció mintája értelmezhető', static function () use ($parse, $sample): void {
        $list = $parse($sample);
        Assert::same([], $list->errors);
        Assert::same(1, count($list->packages));
        $package = $list->packages[0];
        Assert::same(
            ['10001', '9001', '2030-01-15', '20001', '500001', 'MINTA FUVAR', 'ABC123', '70001', 'DOBOZ', 1],
            [
                $package->supplierCode, $package->invoiceNumber, $package->departedOn, $package->customerNumber,
                $package->shipmentNumber, $package->carrierName, $package->vehiclePlate, $package->packageNumber,
                $package->packageType, $package->sequenceNumber,
            ],
        );
        Assert::same(
            [[2, 'DEMO100', 'MINTA LÖKHÁRÍTÓ', 4, '620.00', 'EUR', '4500000001', '000010'],
                [3, 'DEMO100', 'MINTA LÖKHÁRÍTÓ', 3, '465.50', 'EUR', '4500000002', '000020']],
            array_map(static fn ($l): array => [
                $l->lineNumber, $l->itemNumber, $l->itemName, $l->quantity, $l->valueAmount, $l->valueCurrency,
                $l->purchaseOrderNumber, $l->purchaseOrderLine,
            ], $package->lines),
        );
    });

    $suite->unit('Kolli lista: BOM, LF sorvég és záró üres sor nem hiba', static function () use ($parse, $sample): void {
        Assert::same([], $parse("\u{FEFF}" . str_replace("\r\n", "\n", $sample) . "\n\n")->errors);
        Assert::same([], $parse(rtrim($sample))->errors);
    });

    foreach ([
        'üres fájl' => ['', '-:-:FILE_EMPTY'],
        'csak üres sorok' => ["\r\n\r\n", '-:-:FILE_EMPTY'],
        'Windows-1250 kódolás' => [mb_convert_encoding($sample, 'ISO-8859-2', 'UTF-8'), '-:-:ENCODING_INVALID'],
        'a sor közepén megszakadt fájl' => [substr($sample, 0, -9), '3:-:FIELD_COUNT'],
        'hiányzó mező' => [str_replace(';DOBOZ', '', $sample), '1:-:FIELD_COUNT'],
        'ismeretlen sortípus' => [str_replace('C001', 'X001', $sample), '1:-:LINE_TYPE_UNKNOWN'],
        'üres sor a fájl közepén' => [str_replace("C001;\r\n", "C001;\r\n\r\n", $sample), '2:-:FIELD_COUNT'],
        'fejléc nélküli tétel' => [explode("\r\n", $sample, 2)[1], '1:-:LINE_WITHOUT_PACKAGE'],
        'tétel nélküli fejléc' => [explode("\r\n", $sample)[0], '1:-:PACKAGE_EMPTY'],
        'hibás dátum' => [str_replace('20300115', '20300230', $sample), '1:departed_on:FIELD_INVALID'],
        'eltérő számlaszám' => [str_replace('9001;DEMO100;MINTA LÖKHÁRÍTÓ;3', '9009;DEMO100;MINTA LÖKHÁRÍTÓ;3', $sample), '3:invoice_number:INVOICE_MISMATCH'],
        'eltérő kolliazonosító' => [str_replace('000020;70001', '000020;70009', $sample), '3:package_number:PACKAGE_MISMATCH'],
        'eltérő kollisorszám' => [str_replace('000020;70001;D001', '000020;70001;D002', $sample), '3:marker:PACKAGE_MISMATCH'],
        'ismételt beszerzési tétel' => [str_replace('4500000002;000020', '4500000001;000010', $sample), '3:purchase_order_line:PURCHASE_LINE_DUPLICATE'],
    ] as $name => [$content, $expected]) {
        $suite->unit("Kolli lista: {$name}", static function () use ($parse, $codes, $content, $expected): void {
            $actual = $codes($parse($content));
            Assert::true(in_array($expected, $actual, true), "Várt hiba: {$expected}, kapott: " . implode(', ', $actual));
        });
    }

    $suite->unit('Kolli lista: méret- és sorkorlát', static function () use ($codes, $sample): void {
        Assert::same([], (new ColliListParser(strlen($sample), 3))->parse($sample)->errors);
        Assert::same(['-:-:FILE_TOO_LARGE'], $codes((new ColliListParser(strlen($sample) - 1, 3))->parse($sample)));
        Assert::same(['-:-:TOO_MANY_LINES'], $codes((new ColliListParser(strlen($sample), 2))->parse($sample)));
    });

    $suite->unit('Kolli lista: érvénytelen darabszámok', static function () use ($parse, $codes, $sample): void {
        foreach (['0', '-1', '10,0', '10.5', '1e3', ' 4', '', '2147483648', '99999999999999999999', '٤'] as $value) {
            Assert::same(
                ['2:quantity:FIELD_INVALID'],
                $codes($parse(str_replace(';4;620EUR', ";{$value};620EUR", $sample))),
                "Darabszám: „{$value}”",
            );
        }
        Assert::same(2147483647, $parse(str_replace(';4;620EUR', ';2147483647;620EUR', $sample))->packages[0]->lines[0]->quantity);
    });

    $suite->unit('Kolli lista: az összeg szövegként, két tizedessel; a hibás érték nem kerül a hibalistába', static function () use ($parse, $codes, $sample): void {
        foreach (['0EUR' => '0.00', '465,5EUR' => '465.50', '0012.34EUR' => '12.34', '9999999999999.99EUR' => '9999999999999.99'] as $value => $amount) {
            $line = $parse(str_replace('620EUR', $value, $sample))->packages[0]->lines[0];
            Assert::same([$amount, 'EUR'], [$line->valueAmount, $line->valueCurrency]);
        }
        $messages = [];
        foreach (['-1EUR', '1 200EUR', '1.200,50EUR', '1.234EUR', '620', '620eur', '620 EUR', 'EUR', '10000000000000EUR', '1e3EUR'] as $value) {
            $list = $parse(str_replace('620EUR', $value, $sample));
            Assert::same(['2:value:FIELD_INVALID'], $codes($list), "Érték: „{$value}”");
            Assert::same(null, $list->errors[0]->receivedValue);
            $messages[$list->errors[0]->message] = true;
        }
        Assert::same(1, count($messages), 'A hibaüzenet függ a kapott értéktől');
    });

    $suite->unit('Kolli lista: minden hiba egyszerre, sorral, mezővel és kapott értékkel', static function () use ($parse, $codes, $sample): void {
        $list = $parse(strtr($sample, ['MINTA FUVAR' => '', ';4;620EUR' => ';10,5;x', ';3;465.50EUR' => ';0;465.50EUR']));
        Assert::same(
            ['1:carrier_name:FIELD_INVALID', '2:value:FIELD_INVALID', '2:quantity:FIELD_INVALID', '3:quantity:FIELD_INVALID'],
            $codes($list),
        );
        Assert::same(['10,5', '10001'], [$list->errors[2]->receivedValue, $list->errors[2]->supplierCode]);
    });

    $suite->unit('Kolli lista: azonos szállítmány eltérő adatai, ismételt kolli és két szállítmányon szereplő számla', static function () use ($parse, $codes, $row): void {
        $package = static fn (string $shipment, string $plate, string $number): string
            => $row('10001', '900120300115', '20001', $shipment, 'MINTA', $plate, $number, 'DOBOZ', 'C001')
            . $row('20001', '9001', 'DEMO100', 'X', '1', '1EUR', '45', $number . $shipment, $number, 'D001');
        Assert::same(
            ['3:vehicle_plate:SHIPMENT_INCONSISTENT'],
            $codes($parse($package('1', 'AAA', '7') . $package('1', 'BBB', '8'))),
        );
        Assert::same(['3:package_number:PACKAGE_DUPLICATE'], $codes($parse($package('1', 'AAA', '7') . $package('1', 'AAA', '7'))));
        Assert::same(['3:invoice_number:INVOICE_DUPLICATE'], $codes($parse($package('1', 'AAA', '7') . $package('2', 'AAA', '8'))));
    });

    $suite->unit('Kolli lista: összeg és pénznem alakú érték egyik mező hibájában sem jelenik meg', static function () use ($parse, $sample): void {
        // Felcserélt darabszám és érték oszlop.
        $swapped = $parse(str_replace(';4;620EUR', ';620EUR;4', $sample));
        Assert::same(2, count($swapped->errors));
        // Az érték a többi mezőben: számla, kolliazonosító, jelölés, dátum, beszerzési tétel.
        $lists = [$swapped];
        foreach ([
            ["20001;9001;DEMO100;MINTA LÖKHÁRÍTÓ;4", "20001;620EUR;DEMO100;MINTA LÖKHÁRÍTÓ;4"],
            ['000010;70001;D001', '000010;620.00EUR;D001'],
            ['900120300115', '620EUR20300115x'],
            ['4500000001;000010;70001;D001;', "4500000001;620 EUR;70001;D001;\r\n20001;9001;DEMO100;X;1;1EUR;4500000001;620 EUR;70001;D001;"],
        ] as [$from, $to]) {
            $lists[] = $list = $parse(str_replace($from, $to, $sample));
            Assert::true($list->errors !== [], "Nincs hiba: {$to}");
        }
        foreach ($lists as $list) {
            foreach ($list->errors as $error) {
                Assert::notContains('620', (string) $error->receivedValue);
                Assert::notContains('620EUR', $error->message);
            }
        }
        foreach (['-1,5EUR', ' 1 200 huf', '620€', '4500/620EUR', '1.200,50EUR'] as $amount) {
            Assert::true(FileError::looksLikeAmount($amount), "Nem ismert összeg: {$amount}");
        }
        foreach (['10,5', '1e3', 'DEMO100', 'ABC123', '4500000001/000010', 'D001'] as $other) {
            Assert::true(!FileError::looksLikeAmount($other), "Tévesen összeg: {$other}");
        }
    });

    $suite->unit('Kolli lista: az üzenet más beszállító adatát és sorát nem idézi', static function () use ($parse, $row): void {
        $package = static fn (string $supplier, string $plate, string $number): string
            => $row($supplier, '900120300115', '20001', '500001', 'MINTA', $plate, $number, 'DOBOZ', 'C001')
            . $row('20001', '9001', 'DEMO100', 'X', '1', '1EUR', '45', '10', $number, 'D001');
        $own = $parse($package('10001', 'TITOK1', '7') . $package('10001', 'BBB', '7'))->errors;
        $foreign = $parse($package('10001', 'TITOK1', '7') . $package('10002', 'BBB', '7'))->errors;
        Assert::same(['PACKAGE_DUPLICATE', 'SHIPMENT_INCONSISTENT'], array_map(static fn (FileError $e): string => $e->code->value, $foreign));
        Assert::contains('1. sorban', $own[0]->message);
        Assert::contains('1. sorban „TITOK1”', $own[1]->message);
        foreach ($foreign as $error) {
            Assert::notContains('TITOK1', $error->message);
            Assert::notContains('sorban', $error->message);
            Assert::same('10002', $error->supplierCode);
        }
    });
};
