<?php

declare(strict_types=1);

use App\Core\Database;
use App\Domain\Item\ItemStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Input;
use App\Domain\Shared\RequestId;
use App\Domain\Shared\ValidationException;
use App\Domain\Stock\Reference;
use App\Domain\Stock\ReservationLine;
use Tests\Support\Assert;
use Tests\Support\Suite;

return static function (Suite $suite): void {
    $suite->unit('A cikkszám ékezetes betűi is nagybetűssé alakulnak', static function (): void {
        Assert::same('ÁRVÍZTŰRŐ-12/B', Input::itemNumber(' árvíztűrő-12/b '));
    });

    $suite->unit('Az összetett és az elemi ékezetes alak azonos cikkszámot ad', static function (): void {
        Assert::same(Input::itemNumber("\u{0151}r-1"), Input::itemNumber("o\u{030B}r-1"));
    });

    foreach (['üres' => '', 'csak szóköz' => " \u{00A0}", 'vezérlőkarakter' => "A\nB", 'hibás UTF-8' => "A\xFF",
        '65 karakter' => str_repeat('A', 65), 'nagybetűsen túl hosszú' => str_repeat('ß', 40)] as $case => $value) {
        $suite->unit("Hibás cikkszám elutasítva: {$case}", static function () use ($value): void {
            Assert::fails(ErrorCode::InvalidInput, static fn (): string => Input::itemNumber($value));
        });
    }

    $suite->unit('A 64 karakteres cikkszám elfogadott', static function (): void {
        Assert::same(str_repeat('Ő', 64), Input::itemNumber(str_repeat('ő', 64)));
    });

    foreach ([0, -1, 2_147_483_648] as $quantity) {
        $suite->unit("Hibás mennyiség elutasítva: {$quantity}", static function () use ($quantity): void {
            Assert::throws(ValidationException::class, static fn (): ReservationLine => new ReservationLine(1, $quantity));
        });
    }

    $suite->unit('A kérésazonosító csak UUID lehet, és kisbetűsen tárolódik', static function (): void {
        Assert::same(
            'abcdef01-2345-6789-abcd-ef0123456789',
            (new RequestId('ABCDEF01-2345-6789-ABCD-EF0123456789'))->value,
        );
        foreach (['', '123', "abcdef01-2345-6789-abcd-ef0123456789\n", 'gbcdef01-2345-6789-abcd-ef0123456789'] as $bad) {
            Assert::fails(ErrorCode::InvalidInput, static fn (): RequestId => new RequestId($bad));
        }
    });

    $suite->unit('Hibás bizonylathivatkozás elutasítva', static function (): void {
        foreach ([['order', 1], ['', 1], ['ORDER', 0]] as [$type, $id]) {
            Assert::fails(ErrorCode::InvalidInput, static fn (): Reference => new Reference($type, $id));
        }
    });

    $suite->unit('A cikk életciklusa csak a specifikáció átmeneteit engedi (4.2)', static function (): void {
        $allowed = [];
        foreach (ItemStatus::cases() as $from) {
            foreach (ItemStatus::cases() as $to) {
                if ($from->canChangeTo($to)) {
                    $allowed[] = "{$from->value}>{$to->value}";
                }
            }
        }
        Assert::same(
            ['ACTIVE>PHASING_OUT', 'PHASING_OUT>ACTIVE', 'PHASING_OUT>DISCONTINUED', 'DISCONTINUED>ACTIVE'],
            $allowed,
        );
    });

    $suite->unit('Kitöltetlen adatbázis-beállítással nincs kapcsolódás', static function (): void {
        $e = Assert::throws(RuntimeException::class, static fn (): PDO => Database::connect(
            ['host' => 'localhost', 'port' => 3306, 'socket' => '', 'name' => 'x_test', 'user' => '', 'password' => ''],
        ));
        Assert::contains('Hiányzó adatbázis-beállítás', $e->getMessage());
    });
};
