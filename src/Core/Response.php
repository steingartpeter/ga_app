<?php

declare(strict_types=1);

namespace App\Core;

final readonly class Response
{
    private const array SECURITY_HEADERS = [
        'Content-Security-Policy' => "default-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'; "
            . "frame-ancestors 'none'",
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'DENY',
        'Referrer-Policy' => 'same-origin',
        'Cache-Control' => 'no-store',
        // HTTP-n a böngésző figyelmen kívül hagyja, ezért a fejlesztői kiszolgálót nem zavarja.
        'Strict-Transport-Security' => 'max-age=31536000',
    ];

    /** @param array<string, string> $headers */
    public function __construct(public int $status, public string $body = '', public array $headers = [])
    {
    }

    /** @param array<string, mixed> $payload */
    public static function json(array $payload, int $status = 200): self
    {
        // A HEX_TAG miatt a tartalom akkor sem válhat HTML-lé, ha valaki sablonba illeszti.
        return new self(
            $status,
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG),
            ['Content-Type' => 'application/json; charset=utf-8'],
        );
    }

    public static function data(mixed $data, int $status = 200): self
    {
        return self::json(['data' => $data], $status);
    }

    public static function html(string $html, int $status = 200): self
    {
        return new self($status, $html, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    /** Csak az alkalmazás saját címére; a cím soha nem a kérésből származó, ellenőrizetlen érték. */
    public static function redirect(string $path): self
    {
        return new self(303, '', ['Location' => $path]);
    }

    /** @param array<string, string> $headers */
    public function with(array $headers): self
    {
        return new self($this->status, $this->body, [...$this->headers, ...$headers]);
    }

    /** Minden válaszra rákerül; a dinamikus válasz soha nem gyorsítótárazható. */
    public function secured(): self
    {
        return $this->with(self::SECURITY_HEADERS);
    }

    public function send(bool $withBody = true): void
    {
        http_response_code($this->status);
        header_remove('X-Powered-By');
        foreach ($this->headers as $name => $value) {
            header("{$name}: {$value}");
        }
        if ($withBody) {
            echo $this->body;
        }
    }
}
