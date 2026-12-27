<?php

declare(strict_types=1);

namespace App\Domain\Shared;

/** A kliens által előállított UUID, amely egy műveletet azonosít. */
final readonly class RequestId
{
    public string $value;

    public function __construct(string $value)
    {
        if (preg_match('/\A[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i', $value) !== 1) {
            throw new ValidationException(
                ErrorCode::InvalidInput,
                'A kérésazonosító formátuma hibás.',
                ['field' => 'request_id'],
            );
        }
        $this->value = strtolower($value);
    }
}
