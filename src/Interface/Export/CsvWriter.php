<?php

declare(strict_types=1);

namespace App\Interface\Export;

use InvalidArgumentException;

/**
 * Pontosvesszővel tagolt, UTF-8 kódolású CSV, CRLF sorvéggel. A táblázatkezelőben képletként értelmezhető szöveg
 * aposztrófot kap; a számok változatlanok.
 */
final class CsvWriter
{
    /** A tabulátort és a sortörést a táblázatkezelők a képlet elől elhagyhatják. */
    private const string FORMULA_START = "=+-@\t\r\n";

    /** @param list<list<string|int>> $rows */
    public static function write(array $rows): string
    {
        $text = '';
        foreach ($rows as $row) {
            $text .= implode(';', array_map(self::field(...), $row)) . "\r\n";
        }

        return $text;
    }

    private static function field(string|int $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        if (!mb_check_encoding($value, 'UTF-8')) {
            throw new InvalidArgumentException('A CSV mezője nem érvényes UTF-8 szöveg.');
        }
        if ($value !== '' && str_contains(self::FORMULA_START, $value[0])) {
            $value = "'{$value}";
        }

        return strpbrk($value, ";\"\r\n") === false ? $value : '"' . str_replace('"', '""', $value) . '"';
    }
}
