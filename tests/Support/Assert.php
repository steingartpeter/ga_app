<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Shared\DomainException;
use App\Domain\Shared\ErrorCode;
use Throwable;

final class Assert
{
    public static function true(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new AssertionFailed($message);
        }
    }

    public static function same(mixed $expected, mixed $actual, string $message = 'Eltérő érték'): void
    {
        if ($expected !== $actual) {
            throw new AssertionFailed(
                $message . "\n  elvárt:    " . self::show($expected) . "\n  tényleges: " . self::show($actual),
            );
        }
    }

    public static function contains(string $needle, string $text, string $message = 'Hiányzó szövegrész'): void
    {
        self::true(str_contains($text, $needle), "{$message}: „{$needle}” nincs benne ebben: „{$text}”");
    }

    public static function notContains(string $needle, string $text, string $message = 'Tiltott szövegrész'): void
    {
        self::true(!str_contains($text, $needle), "{$message}: „{$needle}” szerepel ebben: „{$text}”");
    }

    /** Pontosan ezzel a hibakóddal elutasított üzleti művelet. */
    public static function fails(ErrorCode $code, callable $work): DomainException
    {
        $e = self::throws(DomainException::class, $work);
        self::same($code->value, $e->errorCode->value, 'Más hibakód: ' . $e->getMessage());

        return $e;
    }

    /**
     * @template T of Throwable
     * @param class-string<T> $class
     * @return T
     */
    public static function throws(string $class, callable $work): Throwable
    {
        try {
            $result = $work();
        } catch (Throwable $e) {
            if ($e instanceof $class) {
                return $e;
            }
            throw $e;
        }
        throw new AssertionFailed("Elvárt hiba: {$class}, de a művelet lefutott: " . self::show($result));
    }

    private static function show(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR)
            ?: get_debug_type($value);
    }
}
