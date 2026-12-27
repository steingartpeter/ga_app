<?php

declare(strict_types=1);

/** Sablonba írt érték: minden adat ezen át kerül a HTML-be. */
function e(string|int|null $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
}
