<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Shared\ErrorCode;

/** Egy külön folyamatban futott művelet eredménye. */
final readonly class Outcome
{
    /**
     * @param array{class: string, code: ErrorCode|null, message: string}|null $error
     * @param list<int> $databaseErrors a menet közben kapott szerverhibák kódjai
     */
    public function __construct(
        public mixed $result,
        public ?array $error,
        public array $databaseErrors,
    ) {
    }

    public function assertSuccess(): void
    {
        Assert::same(null, $this->error, 'A párhuzamos műveletnek sikerülnie kellett volna');
    }

    public function assertRefused(ErrorCode ...$codes): void
    {
        Assert::true($this->error !== null, 'A párhuzamos műveletet el kellett volna utasítani');
        Assert::true(
            in_array($this->error['code'], $codes, true),
            "Más hiba: {$this->error['class']}: {$this->error['message']}",
        );
    }
}
