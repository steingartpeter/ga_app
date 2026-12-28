<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\JsonObject;
use App\Core\Response;
use App\Http\Context;
use App\Http\WarehouseServices;

/** Teljes áthelyezések. */
final readonly class TransferController
{
    public function __construct(private WarehouseServices $warehouse)
    {
    }

    public function index(Context $context): Response
    {
        return Response::data(['transfers' => $this->warehouse->stock()->overview->transfers($context->user()->actor)]);
    }

    public function show(Context $context): Response
    {
        return Response::data($this->warehouse->stock()->overview->transfer($context->user()->actor, $context->parameters['id']));
    }

    public function item(Context $context): Response
    {
        return Response::data($this->warehouse->stock()->overview->transferItem(
            $context->user()->actor,
            $context->parameters['id'],
            $context->request->queryString('code') ?? throw JsonObject::invalid('code'),
        ));
    }

    public function start(Context $context): Response
    {
        $request = $context->request;

        return Response::data($this->warehouse->stock()->movements->startTransfer(
            $context->user()->actor,
            $request->requestId(),
            $request->int('item_id'),
            $request->string('target'),
        )->toArray());
    }

    public function pickUp(Context $context): Response
    {
        $request = $context->request;

        return Response::data($this->warehouse->stock()->movements->pickUpTransfer(
            $context->user()->actor,
            $request->requestId(),
            $context->parameters['id'],
            $request->string('source'),
            $request->optionalBool('take_over') ?? false,
        )->toArray());
    }

    public function confirm(Context $context): Response
    {
        $request = $context->request;

        return Response::data($this->warehouse->stock()->movements->confirmTransfer(
            $context->user()->actor,
            $request->requestId(),
            $context->parameters['id'],
            $request->string('source'),
            $request->string('item_code'),
            $request->string('target'),
            $request->bool('source_empty'),
            $request->optionalInt('found_quantity'),
        )->toArray());
    }

    public function changeTarget(Context $context): Response
    {
        $request = $context->request;

        return Response::data($this->warehouse->stock()->movements->changeTransferTarget(
            $context->user()->actor,
            $request->requestId(),
            $context->parameters['id'],
            $request->string('target'),
        )->toArray());
    }

    public function previousTargetEmpty(Context $context): Response
    {
        $request = $context->request;

        return Response::data($this->warehouse->stock()->movements->confirmPreviousTargetEmpty(
            $context->user()->actor,
            $request->requestId(),
            $context->parameters['id'],
            $request->string('location'),
        )->toArray());
    }

    public function cancel(Context $context): Response
    {
        $request = $context->request;

        return Response::data($this->warehouse->stock()->movements->cancelTransfer(
            $context->user()->actor,
            $request->requestId(),
            $context->parameters['id'],
            $request->optionalString('source'),
        )->toArray());
    }
}
