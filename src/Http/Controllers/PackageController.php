<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\JsonObject;
use App\Core\Response;
use App\Domain\Inbound\PackageStatus;
use App\Domain\Shared\Page;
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

    /** A kipakolásra váró kollik; más állapot listája nincs. */
    public function waiting(Context $context): Response
    {
        $request = $context->request;
        if ($request->queryString('status') !== PackageStatus::Arrived->value) {
            throw JsonObject::invalid('status');
        }

        return Response::data(ReceivingJson::packagePage($this->warehouse->inbound()->overview->waitingPackages(
            $context->user()->actor,
            $request->queryString('number'),
            new Page($request->queryInt('page', 1), $request->queryInt('size', 50)),
        )));
    }

    public function pendingItems(Context $context): Response
    {
        return Response::data(self::pendingItemsFrom($this->warehouse, $context));
    }

    /** @return array<string, mixed> az oldal és a JSON-végpont közös része */
    public static function pendingItemsFrom(WarehouseServices $warehouse, Context $context): array
    {
        $request = $context->request;

        return $warehouse->inbound()->overview->pendingItems(
            $context->user()->actor,
            new Page($request->queryInt('page', 1), $request->queryInt('size', 50)),
        );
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

    public function finish(Context $context): Response
    {
        return Response::data($this->warehouse->inbound()->receiving->finishPackage(
            $context->user()->actor,
            $context->request->requestId(),
            $context->parameters['id'],
        )->toArray());
    }

    public function reopen(Context $context): Response
    {
        return Response::data($this->warehouse->inbound()->receiving->reopenPackage(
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

    /** Téves átvétel javítása; a válaszban vagy a könyvelés, vagy a leltárkérés azonosítója szerepel. */
    public function correctReceipt(Context $context): Response
    {
        $request = $context->request;

        return Response::data($this->warehouse->stock()->movements->correctReceipt(
            $context->user()->actor,
            $request->requestId(),
            $context->parameters['id'],
            $request->int('quantity'),
            $request->string('reason'),
            $request->optionalString('count_location'),
        )->toArray());
    }
}
