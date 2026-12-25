<?php

declare(strict_types=1);

namespace App\Interface\Outbox;

use App\Interface\Transport\TransportSettings;

final readonly class OutboundChannel
{
    public function __construct(public int $id, public string $code, public TransportSettings $transport)
    {
    }
}
