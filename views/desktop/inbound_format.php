<?php

declare(strict_types=1);

/*
 * A beérkeztetés irodai lapjainak közös kiírása: állapotcímkék, napok, darabszámok. Minden visszatérési érték kész,
 * átalakított HTML. A jelentést a szöveg hordozza, nem a szín.
 */
$labels = [
    'notice' => [
        'ANNOUNCED' => ['Várt', 'badge-off'],
        'RECEIVING' => ['Folyamatban', 'badge-info'],
        'DISCREPANCY' => ['Eltérés: döntésre vár', 'badge-warning'],
        'CLOSED' => ['Lezárva', 'badge-ok'],
        'CANCELLED' => ['Visszavonva', 'badge-off'],
    ],
    'package' => [
        'EXPECTED' => ['Várt', 'badge-off'],
        'ARRIVED' => ['Kipakolásra vár', 'badge-info'],
        'DONE' => ['Kész', 'badge-ok'],
    ],
    'receipt' => [
        'VALID' => ['Érvényes', 'badge-ok'],
        'REVERSED' => ['Javítva', 'badge-off'],
        'COUNT_REQUESTED' => ['Leltárra vár', 'badge-warning'],
    ],
    'stock' => [
        'AVAILABLE' => ['Ép', 'badge-ok'],
        'DAMAGED' => ['Sérült', 'badge-danger'],
        'ON_HOLD' => ['Visszatartott', 'badge-warning'],
    ],
    'goods' => [
        'OPEN' => ['Nyitott', 'badge-warning'],
        'RESOLVED' => ['Lezárva', 'badge-ok'],
    ],
    'file' => [
        'RECEIVED' => ['Feldolgozásra vár', 'badge-off'],
        'PROCESSING' => ['Feldolgozás alatt', 'badge-info'],
        'PROCESSED' => ['Feldolgozva', 'badge-ok'],
        'FAILED' => ['Hibás', 'badge-danger'],
        'REJECTED' => ['Elvetve', 'badge-off'],
    ],
    'item' => [
        'ACTIVE' => ['Aktív', 'badge-ok'],
        'PHASING_OUT' => ['Kifutó', 'badge-warning'],
        'DISCONTINUED' => ['Kivezetett', 'badge-danger'],
    ],
];
$number = new NumberFormatter('hu_HU', NumberFormatter::DECIMAL);
$amount = new NumberFormatter('hu_HU', NumberFormatter::DECIMAL);
$amount->setAttribute(NumberFormatter::FRACTION_DIGITS, 2);
$calendar = new IntlDateFormatter('hu_HU', IntlDateFormatter::MEDIUM, IntlDateFormatter::NONE, 'UTC');

return [
    'names' => array_map(static fn (array $kind): array => array_map(static fn (array $label): string => $label[0], $kind), $labels),
    'badge' => static function (string $kind, string $status) use ($labels): string {
        [$text, $class] = $labels[$kind][$status] ?? [$status, 'badge-off'];

        return '<span class="badge ' . e($class) . '">' . e($text) . '</span>';
    },
    /** Naptári nap (2026-12-27), időzóna szerinti átszámítás nélkül. */
    'day' => static fn (?string $date): string => $date === null
        ? '–'
        : e((string) $calendar->format(new DateTimeImmutable($date, new DateTimeZone('UTC')))),
    'time' => static fn (?string $utc): string => $utc === null ? '–' : '<time datetime="' . e($utc) . '">' . e(local_time($utc)) . '</time>',
    'count' => static fn (int $value): string => e((string) $number->format($value)),
    'money' => static fn (?string $value, ?string $currency): string => $value === null
        ? '–'
        : e($amount->format((float) $value) . " {$currency}"),
];
