<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\JsonObject;
use App\Core\Request;
use App\Core\Response;
use App\Domain\Inbound\InboundFileStatus;
use App\Http\Context;
use App\Http\WarehouseServices;

/** Hibás bejövő fájl újraindítása és elvetése. */
final readonly class InboundFileController
{
    public function __construct(private WarehouseServices $warehouse)
    {
    }

    public function restart(Context $context): Response
    {
        $id = $context->parameters['id'];
        $this->warehouse->inbound()->files->restart($context->user()->actor, $id);

        return Response::data(['id' => $id, 'status' => InboundFileStatus::Received->value]);
    }

    public function reject(Context $context): Response
    {
        $id = $context->parameters['id'];
        $this->warehouse->inbound()->files->reject($context->user()->actor, $id, $context->request->string('reason'));

        return Response::data(['id' => $id, 'status' => InboundFileStatus::Rejected->value]);
    }

    /** A lista szűrője; elhagyva minden állapot. */
    public static function status(Request $request): ?InboundFileStatus
    {
        $status = $request->queryString('status');

        return $status === null ? null : (InboundFileStatus::tryFrom($status) ?? throw JsonObject::invalid('status'));
    }
}
