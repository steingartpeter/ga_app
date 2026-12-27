<?php

declare(strict_types=1);

namespace App\Core;

use Closure;

final readonly class Route
{
    public function __construct(
        public string $method,
        public string $pattern,
        public Access $access,
        public Closure $handler,
    ) {
    }

    /** @return array<string, int>|null az útvonal azonosítói; NULL, ha nem illeszkedik */
    public function match(string $path): ?array
    {
        // Az útvonalban csak {név} alakú, pozitív egész azonosító lehet.
        $expression = preg_replace('/\{([a-z_]+)\}/', '(?<$1>[1-9][0-9]{0,17})', $this->pattern);
        if (preg_match("~\\A{$expression}\\z~", $path, $match) !== 1) {
            return null;
        }

        return array_map(intval(...), array_filter($match, is_string(...), ARRAY_FILTER_USE_KEY));
    }
}
