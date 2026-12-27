<?php

declare(strict_types=1);

namespace App\Core;

use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\ValidationException;
use JsonException;
use SensitiveParameter;

/** Egy HTTP-kérés. A tesztek webkiszolgáló nélkül, közvetlenül hozzák létre. */
final readonly class Request
{
    private const int MAX_BODY_BYTES = 65_536;
    private const int MAX_JSON_DEPTH = 16;

    /** @var array<string, string> kisbetűs név → érték */
    private array $headers;

    /**
     * @param string $path útvonal a lekérdezés része nélkül
     * @param array<array-key, mixed> $query
     * @param array<string, string> $headers
     * @param array<array-key, mixed> $cookies
     */
    public function __construct(
        public string $method,
        public string $path,
        private array $query = [],
        array $headers = [],
        #[SensitiveParameter] private array $cookies = [],
        #[SensitiveParameter] private string $body = '',
        private string $remoteAddress = '',
    ) {
        $this->headers = array_change_key_case($headers);
    }

    public static function fromGlobals(): self
    {
        $headers = [];
        foreach ($_SERVER as $name => $value) {
            if (is_string($value) && str_starts_with((string) $name, 'HTTP_')) {
                $headers[str_replace('_', '-', substr((string) $name, 5))] = $value;
            }
        }
        $headers['Content-Type'] = (string) ($_SERVER['CONTENT_TYPE'] ?? '');
        // Eggyel több bájt: így a túl nagy törzs felismerhető, és nem kell teljesen beolvasni.
        $body = file_get_contents('php://input', length: self::MAX_BODY_BYTES + 1);

        return new self(
            (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            explode('?', (string) ($_SERVER['REQUEST_URI'] ?? '/'), 2)[0],
            $_GET,
            $headers,
            $_COOKIE,
            $body === false ? '' : $body,
            (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
        );
    }

    public function header(string $name): string
    {
        return $this->headers[strtolower($name)] ?? '';
    }

    public function cookie(string $name): string
    {
        $value = $this->cookies[$name] ?? '';

        return is_string($value) ? $value : '';
    }

    /** JSON választ vár; minden más cím oldal. */
    public function isApi(): bool
    {
        return str_starts_with($this->path, '/api/');
    }

    public function isMobile(): bool
    {
        return $this->path === '/m' || str_starts_with($this->path, '/m/');
    }

    /** Minden, ami nem biztosan olvasás, állapotváltoztatónak számít. */
    public function changesState(): bool
    {
        return !in_array($this->method, ['GET', 'HEAD'], true);
    }

    /** Automatikus frissítés, amely nem számít a felhasználó tevékenységének. */
    public function isBackground(): bool
    {
        return $this->header('X-Background-Refresh') !== '';
    }

    /**
     * A közvetlen kapcsolat címe. Megbízható proxy mögött a továbbított lista utolsó, nem proxy eleme: az előtte állókat
     * a kliens is beírhatta.
     *
     * @param list<string> $trustedProxies
     */
    public function clientAddress(array $trustedProxies): string
    {
        $address = IpAddress::normalize($this->remoteAddress);
        $trusted = array_map(IpAddress::normalize(...), $trustedProxies);
        $forwarded = array_reverse(explode(',', $this->header('X-Forwarded-For')));
        foreach ($forwarded as $candidate) {
            if ($address === '' || !in_array($address, $trusted, true)) {
                break;
            }
            $next = IpAddress::normalize(trim($candidate));
            if ($next === '') {
                break;
            }
            $address = $next;
        }

        return $address;
    }

    public function queryString(string $name): ?string
    {
        $value = $this->query[$name] ?? null;
        if ($value !== null && (!is_string($value) || !mb_check_encoding($value, 'UTF-8'))) {
            throw self::invalid($name);
        }

        return $value === '' ? null : $value;
    }

    public function queryInt(string $name, int $default): int
    {
        $value = $this->queryString($name);
        if ($value === null) {
            return $default;
        }
        if (preg_match('/\A\d{1,9}\z/', $value) !== 1) {
            throw self::invalid($name);
        }

        return (int) $value;
    }

    // ---------------------------------------------------------------- JSON törzs

    public function string(string $name): string
    {
        $value = $this->json()[$name] ?? null;

        return is_string($value) ? $value : throw self::invalid($name);
    }

    public function optionalString(string $name): ?string
    {
        return ($this->json()[$name] ?? null) === null ? null : $this->string($name);
    }

    public function int(string $name): int
    {
        $value = $this->json()[$name] ?? null;

        return is_int($value) ? $value : throw self::invalid($name);
    }

    /** @return list<string> */
    public function strings(string $name): array
    {
        return $this->listOf($name, is_string(...));
    }

    /** @return list<int> */
    public function ints(string $name): array
    {
        return $this->listOf($name, is_int(...));
    }

    /** @return list<mixed> */
    private function listOf(string $name, callable $isValid): array
    {
        $value = $this->json()[$name] ?? null;
        if (!is_array($value) || !array_is_list($value) || !array_all($value, static fn (mixed $v): bool => $isValid($v))) {
            throw self::invalid($name);
        }

        return $value;
    }

    /** @return array<array-key, mixed> */
    private function json(): array
    {
        if (strlen($this->body) > self::MAX_BODY_BYTES) {
            throw new HttpError(413, ErrorCode::PayloadTooLarge, 'A kérés túl nagy.');
        }
        // Idegen oldal űrlapja ilyen tartalomtípust előzetes engedélykérés nélkül nem küldhet.
        if (strtolower(trim(explode(';', $this->header('Content-Type'))[0])) !== 'application/json') {
            throw new HttpError(415, ErrorCode::UnsupportedMediaType, 'A kérés törzse csak JSON lehet.');
        }
        try {
            $data = json_decode($this->body, true, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $data = null;
        }

        return is_array($data) ? $data : throw new ValidationException(ErrorCode::InvalidInput, 'A kérés törzse hibás.');
    }

    private static function invalid(string $name): ValidationException
    {
        // A név mindig a kódból való, nem a kérésből.
        return new ValidationException(
            ErrorCode::InvalidInput,
            "Hiányzó vagy hibás mező: {$name}.",
            ['field' => $name],
        );
    }
}
