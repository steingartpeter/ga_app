<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\JsonObject;
use App\Core\Response;
use App\Domain\Stock\StockStatus;
use App\Http\Context;
use App\Http\ReceivingJson;
use App\Http\WarehouseServices;

/** Egy kolli és a tételeinek készletre vétele. */
final readonly class PackageController
{
    public function __construct(private WarehouseServices $warehouse)
    {
    }

    public function show(Context $context): Response
    {
        return Response::data(ReceivingJson::package($this->warehouse->inbound()->overview->package(
            $context->user()->actor,
            $context->parameters['id'],
        )));
    }

    public function item(Context $context): Response
    {
        return Response::data(ReceivingJson::item($this->warehouse->inbound()->overview->packageItem(
            $context->user()->actor,
            $context->parameters['id'],
            $context->request->queryString('code') ?? throw JsonObject::invalid('code'),
        )));
    }

    public function receipts(Context $context): Response
    {
        return Response::data(ReceivingJson::receipts($this->warehouse->inbound()->overview->receipts(
            $context->user()->actor,
            $context->parameters['id'],
        )));
    }

    public function undoArrival(Context $context): Response
    {
        return Response::data($this->warehouse->inbound()->receiving->undoArrival(
            $context->user()->actor,
            $context->request->requestId(),
            $context->parameters['id'],
        )->toArray());
    }

    public function receive(Context $context): Response
    {
        $request = $context->request;

        return Response::data($this->warehouse->stock()->movements->receive(
            $context->user()->actor,
            $request->requestId(),
            $context->parameters['id'],
            $request->string('item_code'),
            $request->string('location'),
            $request->int('quantity'),
            StockStatus::tryFrom($request->string('status')) ?? throw JsonObject::invalid('status'),
            $request->bool('surplus_confirmed'),
        )->toArray());
    }

    public function addLine(Context $context): Response
    {
        return Response::data($this->warehouse->inbound()->notices->addLine(
            $context->user()->actor,
            $context->request->requestId(),
            $context->parameters['id'],
            $context->request->string('item_code'),
        )->toArray());
    }
}
