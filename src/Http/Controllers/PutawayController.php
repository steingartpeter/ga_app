<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\JsonObject;
use App\Core\Response;
use App\Http\Context;
use App\Http\WarehouseServices;

/** A helyek tartalma, a szabad helyek és a betárolás. */
final readonly class PutawayController
{
    public function __construct(private WarehouseServices $warehouse)
    {
    }

    public function location(Context $context): Response
    {
        return Response::data($this->warehouse->stock()->overview->location(
            $context->user()->actor,
            $context->request->queryString('barcode') ?? throw JsonObject::invalid('barcode'),
        ));
    }

    public function freeLocations(Context $context): Response
    {
        return Response::data($this->warehouse->stock()->overview->freeLocations(
            $context->user()->actor,
            $context->request->queryString('q'),
        ));
    }

    public function target(Context $context): Response
    {
        return Response::data($this->warehouse->stock()->overview->putawayTarget(
            $context->user()->actor,
            $context->request->queryString('source') ?? throw JsonObject::invalid('source'),
            $context->request->queryString('code') ?? throw JsonObject::invalid('code'),
        ));
    }

    public function putAway(Context $context): Response
    {
        $request = $context->request;

        return Response::data($this->warehouse->stock()->movements->putAway(
            $context->user()->actor,
            $request->requestId(),
            $request->string('source'),
            $request->string('item_code'),
            $request->int('quantity'),
            $request->string('target'),
        )->toArray());
    }
}
