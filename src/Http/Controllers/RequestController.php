<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Response;
use App\Domain\Shared\RequestExecutor;
use App\Http\Context;

/** A felület függő kérései. */
final readonly class RequestController
{
    public function __construct(private RequestExecutor $requests)
    {
    }

    public function cancel(Context $context): Response
    {
        return Response::data([
            'recorded' => $this->requests->cancel($context->user()->actor, $context->request->requestId()),
        ]);
    }
}
