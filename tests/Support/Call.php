<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Shared\RequestId;
use App\Domain\Stock\StockServices;
use App\Domain\User\Actor;

/** Egy szolgáltatáshívás adatként: megismételhető, más felhasználóval futtatható, külön folyamatnak átadható. */
final readonly class Call
{
    /** @param list<mixed> $arguments a felhasználó és a kérésazonosító nélkül */
    public function __construct(
        public Actor $actor,
        public string $method,
        public array $arguments,
        /** Csak a készletmozgató szolgáltatásnál; a cikktörzs műveleteinél NULL. */
        public ?RequestId $requestId,
    ) {
    }

    public static function newRequestId(): RequestId
    {
        return new RequestId(vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4)));
    }

    public function run(StockServices $services): mixed
    {
        return $this->requestId === null
            ? $services->items->{$this->method}($this->actor, ...$this->arguments)
            : $services->movements->{$this->method}($this->actor, $this->requestId, ...$this->arguments);
    }

    public function by(Actor $actor): self
    {
        return new self($actor, $this->method, $this->arguments, $this->requestId);
    }

    public function withNewRequestId(): self
    {
        return new self(
            $this->actor,
            $this->method,
            $this->arguments,
            $this->requestId === null ? null : self::newRequestId(),
        );
    }
}
