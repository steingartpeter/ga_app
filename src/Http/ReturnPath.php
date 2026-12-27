<?php

declare(strict_types=1);

namespace App\Http;

use App\Core\HttpError;
use App\Core\Router;

/** Belépés után csak az alkalmazás létező, belépést igénylő oldalára lehet továbbmenni, külső címre soha. */
final readonly class ReturnPath
{
    public function __construct(private Router $router)
    {
    }

    /** NULL: a megadott cím nem használható. */
    public function accepted(?string $path): ?string
    {
        // Egyetlen perjellel kezdődő, egyszerű útvonal: teljes cím, „//gép” és vezérlőkarakter nem lehet.
        if ($path === null || preg_match('~\A/(?:[a-z0-9-]+(?:/[a-z0-9-]+)*)?\z~', $path) !== 1
            || str_starts_with($path, '/api/')
        ) {
            return null;
        }
        try {
            return $this->router->match('GET', $path)[0]->access->isPublic ? null : $path;
        } catch (HttpError) {
            return null;
        }
    }
}
