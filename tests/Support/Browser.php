<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Request;
use App\Core\Response;
use App\Core\SessionManager;
use App\Http\Kernel;

/** Egy böngésző nyitott lapja: megőrzi a sütit, a legutóbb kapott CSRF-tokent és a lap felhasználóját. */
final class Browser
{
    public string $cookie = '';
    public string $csrf = '';
    /** Minden /api/ kérés X-Expected-User fejléce, az utolsó sikeres belépésé; NULL: a fejléc elmarad. */
    public int|string|null $expectedUser = null;

    public function __construct(private readonly Kernel $kernel, private readonly string $address)
    {
    }

    /**
     * @param array<array-key, mixed>|null $body
     * @param array<string, string> $headers
     */
    public function send(string $method, string $url, ?array $body = null, array $headers = []): Response
    {
        $parts = explode('?', $url, 2);
        parse_str($parts[1] ?? '', $query);
        $isRead = in_array($method, ['GET', 'HEAD'], true);
        $response = $this->kernel->handle(new Request(
            $method,
            $parts[0],
            $query,
            $headers + $this->expectation($parts[0]) + ($isRead ? [] : ['Content-Type' => 'application/json']
                + ($this->csrf === '' ? [] : ['X-CSRF-Token' => $this->csrf])),
            $this->cookie === '' ? [] : [SessionManager::COOKIE => $this->cookie],
            $isRead ? '' : json_encode((object) $body, JSON_THROW_ON_ERROR),
            $this->address,
        ));
        $this->remember($response);

        return $response;
    }

    /** @param array<string, string> $headers */
    public function get(string $url, array $headers = []): Response
    {
        return $this->send('GET', $url, headers: $headers);
    }

    /** @param array<array-key, mixed> $body */
    public function post(string $url, array $body = []): Response
    {
        return $this->send('POST', $url, $body);
    }

    /** Szükség esetén előbb megnyitja a belépőoldalt a sütiért és a tokenért. */
    public function login(string $username, string $password, string $surface = 'desktop', ?string $returnTo = null): Response
    {
        if ($this->cookie === '') {
            $this->get($surface === 'mobile' ? '/m/login' : '/login');
        }

        return $this->post('/api/login', [
            'username' => $username, 'password' => $password, 'surface' => $surface, 'return_to' => $returnTo,
        ]);
    }

    /** A válasz data része. @return array<string, mixed> */
    public static function data(Response $response, int $status = 200): array
    {
        Assert::same($status, $response->status, "HTTP-státusz ({$response->body})");

        return json_decode($response->body, true, flags: JSON_THROW_ON_ERROR)['data'];
    }

    /** A JSON hibaválasz ellenőrzése. @return array<string, mixed> az error rész */
    public static function error(Response $response, int $status, string $code): array
    {
        $error = json_decode($response->body, true)['error'] ?? null;
        Assert::same([$status, $code], [$response->status, $error['code'] ?? null], "Hibaválasz ({$response->body})");

        return $error;
    }

    /** @return array<string, string> */
    private function expectation(string $path): array
    {
        return $this->expectedUser === null || !str_starts_with($path, '/api/')
            ? []
            : ['X-Expected-User' => (string) $this->expectedUser];
    }

    private function remember(Response $response): void
    {
        $name = preg_quote(SessionManager::COOKIE, '/');
        if (preg_match("/\\A{$name}=([^;]*);/", $response->headers['Set-Cookie'] ?? '', $match) === 1) {
            $this->cookie = $match[1];
        }
        if (preg_match('/name="csrf-token" content="([0-9a-f]{64})"/', $response->body, $match) === 1) {
            $this->csrf = $match[1];
        }
        if (($response->headers['Content-Type'] ?? '') === 'application/json; charset=utf-8') {
            $data = json_decode($response->body, true)['data'] ?? [];
            $this->csrf = $data['csrf_token'] ?? $this->csrf;
            $this->expectedUser = $data['user_id'] ?? $this->expectedUser;
        }
    }
}
