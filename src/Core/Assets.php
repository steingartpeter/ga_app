<?php

declare(strict_types=1);

namespace App\Core;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Stílusok, modulok és képek a public/assets mappából, build lépés nélküli verziózással.
 *
 * Minden cím a teljes mappa tartalmának lenyomatát hordozza. A stílus és a kép közvetlenül a webkiszolgálótól jön:
 * /assets/css/base.css?v=<lenyomat>. A modulok egymást importálják, és a lekérdezési rész az importra nem öröklődik, ezért
 * náluk a lenyomat az útvonal része, és a front controller adja ki őket: /index.php/assets/<lenyomat>/js/core/api.js. Az
 * index.php előtag azért kell, mert a PHP beépített kiszolgálója a nem létező, kiterjesztéses címet 404-gyel lezárja.
 */
final readonly class Assets
{
    /** A névben pont csak a kiterjesztés előtt lehet, ezért a mappából kilépni nem lehet. */
    private const string PATTERN = '~\A/index\.php/assets/([0-9a-f]{16})/(js/(?:[a-z0-9-]+/)*[a-z0-9-]+\.js)\z~';

    public function __construct(private string $directory)
    {
    }

    /** @param string $file a mappához viszonyított név, pl. css/base.css */
    public function url(string $file): string
    {
        return str_ends_with($file, '.js')
            ? "/index.php/assets/{$this->version()}/{$file}"
            : "/assets/{$file}?v={$this->version()}";
    }

    /** Modul kiadása. NULL: a kérés nem létező modulra mutat. Munkamenet és adatbázis nem kell hozzá. */
    public function respond(Request $request): ?Response
    {
        if ($request->changesState() || preg_match(self::PATTERN, $request->path, $match) !== 1
            || !is_file("{$this->directory}/{$match[2]}")
        ) {
            return null;
        }
        // Frissítés előtt megnyitott oldal még a régi címet kéri: a mostani tartalmat kapja, de nem tárolhatja el.
        $cache = $match[1] === $this->version() ? 'public, max-age=31536000, immutable' : 'no-store';

        return new Response(
            200,
            (string) file_get_contents("{$this->directory}/{$match[2]}"),
            ['Content-Type' => 'text/javascript; charset=utf-8'],
        )->secured()->with(['Cache-Control' => $cache]);
    }

    private function version(): string
    {
        $hashes = [];
        $files = new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($files) as $path => $file) {
            $hashes[substr($path, strlen($this->directory))] = hash_file('xxh128', $path);
        }
        ksort($hashes);

        return substr(hash('sha256', serialize($hashes)), 0, 16);
    }
}
