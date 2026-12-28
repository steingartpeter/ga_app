<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\JsonObject;
use App\Core\Request;
use App\Core\Response;
use App\Domain\Stock\StockStatus;
use App\Http\Context;
use App\Http\WarehouseServices;

/** Áru zárolása és feloldása. */
final readonly class BlockingController
{
    public function __construct(private WarehouseServices $warehouse)
    {
    }

    public function index(Context $context): Response
    {
        return Response::data(['tasks' => $this->warehouse->stock()->overview->blockingTasks($context->user()->actor)]);
    }

    public function show(Context $context): Response
    {
        return Response::data(
            $this->warehouse->stock()->overview->blockingTask($context->user()->actor, $context->parameters['id']),
        );
    }

    public function target(Context $context): Response
    {
        return Response::data($this->warehouse->stock()->overview->blockingTarget(
            $context->user()->actor,
            $context->request->queryString('source') ?? throw JsonObject::invalid('source'),
            $context->request->queryString('code') ?? throw JsonObject::invalid('code'),
        ));
    }

    public function startBlock(Context $context): Response
    {
        $request = $context->request;

        return Response::data($this->warehouse->stock()->movements->startBlock(
            $context->user()->actor,
            $request->requestId(),
            $request->string('source'),
            $request->string('item_code'),
            self::status($request, 'source_status'),
            $request->int('quantity'),
            $request->string('target'),
            self::status($request, 'target_status'),
        )->toArray());
    }

    public function startUnblock(Context $context): Response
    {
        $request = $context->request;

        return Response::data($this->warehouse->stock()->movements->startUnblock(
            $context->user()->actor,
            $request->requestId(),
            $request->string('source'),
            $request->string('item_code'),
            self::status($request, 'source_status'),
            $request->int('quantity'),
            $request->optionalString('target'),
        )->toArray());
    }

    public function confirmBlock(Context $context): Response
    {
        $request = $context->request;

        return Response::data($this->warehouse->stock()->movements->confirmBlock(
            $context->user()->actor,
            $request->requestId(),
            $context->parameters['id'],
            $request->string('target'),
        )->toArray());
    }

    public function confirmUnblock(Context $context): Response
    {
        $request = $context->request;

        return Response::data($this->warehouse->stock()->movements->confirmUnblock(
            $context->user()->actor,
            $request->requestId(),
            $context->parameters['id'],
            $request->string('target'),
        )->toArray());
    }

    public function cancel(Context $context): Response
    {
        return Response::data($this->warehouse->stock()->movements->cancelBlocking(
            $context->user()->actor,
            $context->request->requestId(),
            $context->parameters['id'],
        )->toArray());
    }

    private static function status(Request $request, string $field): StockStatus
    {
        return StockStatus::tryFrom($request->string($field)) ?? throw JsonObject::invalid($field);
    }
}
