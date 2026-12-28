<?php

declare(strict_types=1);

namespace App\Core;

use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\RequestId;
use App\Domain\Shared\ValidationException;
use JsonException;
use SensitiveParameter;

/** Egy HTTP-kérés. A tesztek webkiszolgáló nélkül, közvetlenül hozzák létre. */
final readonly class Request
{
    private const string EXPECTED_USER = 'X-Expected-User';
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
     * A lap felhasználója, ahogy a felület tudja. Csak összevetésre való: jogot és szűrőt nem adhat.
     *
     * @return int|null NULL: a fejléc hiányzik, és ez itt megengedett
     */
    public function expectedUserId(bool $isOptional): ?int
    {
        $value = $this->header(self::EXPECTED_USER);
        if ($value === '' && $isOptional) {
            return null;
        }

        return preg_match('/\A[1-9][0-9]{0,17}\z/', $value) === 1
            ? (int) $value
            : throw JsonObject::invalid(self::EXPECTED_USER);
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
            throw JsonObject::invalid($name);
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
            throw JsonObject::invalid($name);
        }

        return (int) $value;
    }

    // ---------------------------------------------------------------- JSON törzs

    public function string(string $name): string
    {
        return $this->json()->string($name);
    }

    public function optionalString(string $name): ?string
    {
        return $this->json()->optionalString($name);
    }

    public function int(string $name): int
    {
        return $this->json()->int($name);
    }

    public function optionalInt(string $name): ?int
    {
        return $this->json()->optionalInt($name);
    }

    public function bool(string $name): bool
    {
        return $this->json()->bool($name);
    }

    public function optionalBool(string $name): ?bool
    {
        return $this->json()->optionalBool($name);
    }

    public function nullableObject(string $name): ?JsonObject
    {
        return $this->json()->nullableObject($name);
    }

    /** @return list<string> */
    public function strings(string $name): array
    {
        return $this->json()->strings($name);
    }

    /** @return list<int> */
    public function ints(string $name): array
    {
        return $this->json()->ints($name);
    }

    /** @return list<JsonObject> */
    public function objects(string $name): array
    {
        return $this->json()->objects($name);
    }

    /** Az ismételhető műveletek azonosítója; hiánya is hiba. */
    public function requestId(): RequestId
    {
        return new RequestId($this->string('request_id'));
    }

    private function json(): JsonObject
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

        return is_array($data)
            ? new JsonObject($data)
            : throw new ValidationException(ErrorCode::InvalidInput, 'A kérés törzse hibás.');
    }
}
