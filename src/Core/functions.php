<?php

declare(strict_types=1);

/** Sablonba írt érték: minden adat ezen át kerül a HTML-be. */
function e(string|int|null $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
}

/** UTC időpont (ISO 8601) a felület időzónájában, magyar alakban; NULL értékre üres szöveg. */
function local_time(?string $utc): string
{
    if ($utc === null) {
        return '';
    }
    $format = new IntlDateFormatter('hu_HU', IntlDateFormatter::MEDIUM, IntlDateFormatter::SHORT, 'Europe/Budapest');

    return (string) $format->format(new DateTimeImmutable($utc));
}
