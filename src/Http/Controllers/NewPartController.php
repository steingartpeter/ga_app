<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\JsonObject;
use App\Core\Response;
use App\Domain\Item\ItemDimensions;
use App\Http\Context;
use App\Http\WarehouseServices;

/** Új cikkek méretei és standard helyük kijelölése. */
final readonly class NewPartController
{
    public function __construct(private WarehouseServices $warehouse)
    {
    }

    public function index(Context $context): Response
    {
        return Response::data(['items' => $this->warehouse->stock()->overview->newParts($context->user()->actor)]);
    }

    public function show(Context $context): Response
    {
        return Response::data($this->warehouse->stock()->overview->newPart($context->user()->actor, $context->parameters['id']));
    }

    public function item(Context $context): Response
    {
        return Response::data($this->warehouse->stock()->overview->newPartItem(
            $context->user()->actor,
            $context->parameters['id'],
            $context->request->queryString('source') ?? throw JsonObject::invalid('source'),
            $context->request->queryString('code') ?? throw JsonObject::invalid('code'),
        ));
    }

    public function recordDimensions(Context $context): Response
    {
        $request = $context->request;
        $dimensions = new ItemDimensions(
            $request->int('length_mm'),
            $request->int('width_mm'),
            $request->int('height_mm'),
            $request->int('weight_g'),
        );
        $previous = $request->nullableObject('previous');
        $this->warehouse->stock()->items->recordDimensions(
            $context->user()->actor,
            $context->parameters['id'],
            $dimensions,
            $previous === null ? null : new ItemDimensions(
                $previous->int('length_mm'),
                $previous->int('width_mm'),
                $previous->int('height_mm'),
                $previous->int('weight_g'),
            ),
        );

        return Response::data(['dimensions' => $dimensions->toArray()]);
    }

    public function assign(Context $context): Response
    {
        $request = $context->request;

        return Response::data($this->warehouse->stock()->movements->assignStandardLocation(
            $context->user()->actor,
            $request->requestId(),
            $request->string('source'),
            $request->string('item_code'),
            $request->string('target'),
        )->toArray());
    }
}
