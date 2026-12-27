<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Response;
use App\Domain\Inbound\ManualPackage;
use App\Http\Context;
use App\Http\WarehouseServices;

/** Egy avizó kiegészítése átvétel közben. */
final readonly class NoticeController
{
    public function __construct(private WarehouseServices $warehouse)
    {
    }

    public function reportUnknownGoods(Context $context): Response
    {
        $request = $context->request;

        return Response::data($this->warehouse->inbound()->receiving->reportUnknownGoods(
            $context->user()->actor,
            $request->requestId(),
            $context->parameters['id'],
            $request->string('description'),
            $request->int('quantity'),
            $request->optionalInt('package_id'),
        )->toArray());
    }

    public function addPackage(Context $context): Response
    {
        $request = $context->request;

        return Response::data($this->warehouse->inbound()->notices->addPackage(
            $context->user()->actor,
            $request->requestId(),
            $context->parameters['id'],
            new ManualPackage(
                $request->string('package_number'),
                $request->strings('item_codes'),
                $request->optionalString('invoice_number'),
            ),
        )->toArray());
    }
}
