<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\JsonObject;
use App\Core\Response;
use App\Domain\Inbound\NoticeStatus;
use App\Domain\Shared\Page;
use App\Http\Context;
use App\Http\ReceivingJson;
use App\Http\WarehouseServices;

/** Szállítmányok az átvételhez, és a meg nem érkezettek lezárása. */
final readonly class ShipmentController
{
    public function __construct(private WarehouseServices $warehouse)
    {
    }

    public function index(Context $context): Response
    {
        return Response::data(self::listFrom($this->warehouse, $context));
    }

    /** @return array<string, mixed> a lista a lekérdezés szűrőivel; az oldal és a JSON-végpont közös része */
    public static function listFrom(WarehouseServices $warehouse, Context $context): array
    {
        $request = $context->request;

        return ReceivingJson::shipmentPage($warehouse->inbound()->overview->shipmentPage(
            $context->user()->actor,
            self::statuses($request->queryString('status')),
            $request->queryString('q'),
            new Page($request->queryInt('page', 1), $request->queryInt('size', 50)),
        ));
    }

    public function show(Context $context): Response
    {
        return Response::data(ReceivingJson::shipmentWithPackages($this->warehouse->inbound()->overview->shipment(
            $context->user()->actor,
            $context->parameters['id'],
        )));
    }

    public function differences(Context $context): Response
    {
        return Response::data(ReceivingJson::differences($this->warehouse->inbound()->overview->differences(
            $context->user()->actor,
            $context->parameters['id'],
        )));
    }

    public function arrive(Context $context): Response
    {
        return Response::data($this->warehouse->inbound()->receiving->arrivePackage(
            $context->user()->actor,
            $context->request->requestId(),
            $context->parameters['id'],
            $context->request->string('package_number'),
            $context->request->string('zone'),
        )->toArray());
    }

    public function finish(Context $context): Response
    {
        return Response::data($this->warehouse->inbound()->receiving->finishReceiving(
            $context->user()->actor,
            $context->request->requestId(),
            $context->parameters['id'],
        )->toArray());
    }

    public function closeNotArrived(Context $context): Response
    {
        return Response::data($this->warehouse->inbound()->notices->closeNotArrived(
            $context->user()->actor,
            $context->request->requestId(),
            $context->parameters['id'],
            $context->request->string('note'),
        )->toArray());
    }

    public function cancel(Context $context): Response
    {
        return Response::data($this->warehouse->inbound()->notices->cancelShipment(
            $context->user()->actor,
            $context->request->requestId(),
            $context->parameters['id'],
            $context->request->string('reason'),
        )->toArray());
    }

    /** @return list<NoticeStatus> */
    public static function statuses(?string $list): array
    {
        return array_map(
            static fn (string $status): NoticeStatus => NoticeStatus::tryFrom($status) ?? throw JsonObject::invalid('status'),
            $list === null ? [] : array_values(array_unique(explode(',', $list))),
        );
    }
}
