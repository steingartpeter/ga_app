<?php

declare(strict_types=1);

namespace App\Core;

use App\Domain\Shared\ErrorCode;
use Closure;
use LogicException;

final class Router
{
    /** @var list<Route> */
    private array $routes = [];

    /** A hozzáférési szabály nélküli útvonal programhiba: az alkalmazás el sem indul vele. */
    public function add(string $method, string $pattern, ?Access $access, Closure $handler): void
    {
        if ($access === null) {
            throw new LogicException("Hiányzó hozzáférési szabály: {$method} {$pattern}");
        }
        foreach ($this->routes as $route) {
            if ($route->method === $method && $route->pattern === $pattern) {
                throw new LogicException("Kétszer megadott útvonal: {$method} {$pattern}");
            }
        }
        $this->routes[] = new Route($method, $pattern, $access, $handler);
    }

    /** @return list<Route> */
    public function routes(): array
    {
        return $this->routes;
    }

    /** @return array{Route, array<string, int>} */
    public function match(string $method, string $path): array
    {
        $method = $method === 'HEAD' ? 'GET' : $method;
        $allowed = [];
        foreach ($this->routes as $route) {
            $parameters = $route->match($path);
            if ($parameters === null) {
                continue;
            }
            if ($route->method === $method) {
                return [$route, $parameters];
            }
            $allowed[] = $route->method;
        }
        if ($allowed !== []) {
            throw new HttpError(405, ErrorCode::MethodNotAllowed, 'A kérés módja itt nem megengedett.', [
                'Allow' => implode(', ', $allowed),
            ]);
        }
        throw new HttpError(404, ErrorCode::NotFound, 'A keresett oldal vagy adat nem található.');
    }
}
