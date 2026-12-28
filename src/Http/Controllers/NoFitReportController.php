<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Response;
use App\Http\Context;
use App\Http\WarehouseServices;

/** „Nem fér el” jelzések. */
final readonly class NoFitReportController
{
    public function __construct(private WarehouseServices $warehouse)
    {
    }

    public function index(Context $context): Response
    {
        return Response::data(['reports' => $this->warehouse->stock()->overview->noFitReports($context->user()->actor)]);
    }

    public function show(Context $context): Response
    {
        return Response::data($this->warehouse->stock()->overview->noFitReport($context->user()->actor, $context->parameters['id']));
    }

    public function report(Context $context): Response
    {
        $request = $context->request;

        return Response::data($this->warehouse->stock()->movements->reportNoFit(
            $context->user()->actor,
            $request->requestId(),
            $request->int('package_id'),
            $request->string('item_code'),
            $request->int('quantity'),
        )->toArray());
    }

    public function cancel(Context $context): Response
    {
        $request = $context->request;

        return Response::data($this->warehouse->stock()->movements->cancelNoFitReport(
            $context->user()->actor,
            $request->requestId(),
            $context->parameters['id'],
        )->toArray());
    }

    public function resolve(Context $context): Response
    {
        $request = $context->request;

        return Response::data($this->warehouse->stock()->movements->resolveNoFit(
            $context->user()->actor,
            $request->requestId(),
            $context->parameters['id'],
            $request->string('target'),
        )->toArray());
    }
}
