<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Shared\RequestId;
use App\Domain\User\Actor;

/** Egy szolgáltatáshívás adatként: megismételhető, más felhasználóval futtatható, külön folyamatnak átadható. */
final readonly class Call
{
    /** @param list<mixed> $arguments a felhasználó és a kérésazonosító nélkül */
    public function __construct(
        public Actor $actor,
        public string $method,
        public array $arguments,
        /** A cikktörzs műveleteinél NULL. */
        public ?RequestId $requestId,
    ) {
    }

    public static function newRequestId(): RequestId
    {
        return new RequestId(vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4)));
    }

    public function run(Services $services): mixed
    {
        $identity = $this->requestId === null ? [$this->actor] : [$this->actor, $this->requestId];

        return $services->owning($this->method)->{$this->method}(...$identity, ...$this->arguments);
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
