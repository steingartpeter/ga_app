<?php

declare(strict_types=1);

namespace App\Core;

use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\ValidationException;
use SensitiveParameter;

/**
 * A kérés törzsének egy objektuma. Típust nem alakít át: a "5" nem szám, az 1 nem logikai érték. Elhagyható mezőnél a
 * hiányzó és a null érték ugyanazt jelenti.
 */
final readonly class JsonObject
{
    /**
     * @param array<array-key, mixed> $data
     * @param string $path beágyazott objektumnál a helye, például „packages.0.”
     */
    public function __construct(#[SensitiveParameter] private array $data, private string $path = '')
    {
    }

    public function string(string $name): string
    {
        $value = $this->data[$name] ?? null;

        return is_string($value) ? $value : throw self::invalid($this->path . $name);
    }

    public function optionalString(string $name): ?string
    {
        return ($this->data[$name] ?? null) === null ? null : $this->string($name);
    }

    public function int(string $name): int
    {
        $value = $this->data[$name] ?? null;

        return is_int($value) ? $value : throw self::invalid($this->path . $name);
    }

    public function optionalInt(string $name): ?int
    {
        return ($this->data[$name] ?? null) === null ? null : $this->int($name);
    }

    /** Alapértéke szándékosan nincs: a megerősítést vagy annak hiányát a felületnek ki kell mondania. */
    public function bool(string $name): bool
    {
        $value = $this->data[$name] ?? null;

        return is_bool($value) ? $value : throw self::invalid($this->path . $name);
    }

    public function optionalBool(string $name): ?bool
    {
        return ($this->data[$name] ?? null) === null ? null : $this->bool($name);
    }

    /** Beágyazott objektum, amelyet a kérésnek meg kell adnia, de null is lehet; itt a hiány hiba. */
    public function nullableObject(string $name): ?self
    {
        $value = $this->data[$name] ?? null;
        if (!array_key_exists($name, $this->data) || ($value !== null && (!is_array($value) || array_is_list($value)))) {
            throw self::invalid($this->path . $name);
        }

        return $value === null ? null : new self($value, "{$this->path}{$name}.");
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

    /** @return list<self> */
    public function objects(string $name): array
    {
        // Az üres objektum és az üres lista itt nem különböztethető meg; a kötelező mezők hiánya mindkettőt elutasítja.
        $items = $this->listOf($name, static fn (mixed $v): bool => is_array($v) && ($v === [] || !array_is_list($v)));

        return array_map(
            fn (array $item, int $index): self => new self($item, "{$this->path}{$name}.{$index}."),
            $items,
            array_keys($items),
        );
    }

    /** @param string $name mindig a kódból való, nem a kérésből */
    public static function invalid(string $name): ValidationException
    {
        return new ValidationException(
            ErrorCode::InvalidInput,
            "Hiányzó vagy hibás mező: {$name}.",
            ['field' => $name],
        );
    }

    /** @return list<mixed> */
    private function listOf(string $name, callable $isValid): array
    {
        $value = $this->data[$name] ?? null;
        if (!is_array($value) || !array_is_list($value) || !array_all($value, static fn (mixed $v): bool => $isValid($v))) {
            throw self::invalid($this->path . $name);
        }

        return $value;
    }
}
