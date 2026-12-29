<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Response;
use App\Domain\Shared\Input;
use App\Domain\Shared\ValidationException;
use App\Http\Context;
use App\Http\WarehouseServices;

/** Új cikk felvétele. */
final readonly class ItemController
{
    public function __construct(private WarehouseServices $warehouse)
    {
    }

    public function create(Context $context): Response
    {
        $request = $context->request;
        $item = $this->warehouse->stock()->items->create(
            $context->user()->actor,
            $request->int('owner_id'),
            $request->string('item_number'),
            $request->string('name'),
            $request->optionalString('barcode'),
        );

        return Response::data([
            'item_id' => $item->id,
            'owner_id' => $item->ownerId,
            'item_number' => $item->itemNumber,
            'item_name' => $item->name,
        ], 201);
    }

    /**
     * Az űrlap kezdőértékei a címből. Kényelmi adat: ami hibás vagy nem látható, üzenet nélkül kimarad.
     *
     * @param list<array{id: int, code: string, name: string}> $owners a választható tulajdonosok
     * @return array{owner_id: int|null, item_number: string|null, file_id: int|null}
     */
    public static function prefill(WarehouseServices $warehouse, Context $context, array $owners): array
    {
        $request = $context->request;
        $ownerId = self::valid(static fn (): int => $request->queryInt('owner_id', 0));
        $fileId = self::valid(static fn (): int => $request->queryInt('file_id', 0));

        return [
            'owner_id' => in_array($ownerId, array_column($owners, 'id'), true) ? $ownerId : null,
            'item_number' => self::valid(static fn (): string => Input::itemNumber($request->queryString('item_number') ?? '')),
            'file_id' => $fileId !== null && $warehouse->inbound()->overview->canSeeFile($context->user()->actor, $fileId)
                ? $fileId
                : null,
        ];
    }

    /**
     * @template T
     * @param callable(): T $read
     * @return T|null
     */
    private static function valid(callable $read): mixed
    {
        try {
            return $read();
        } catch (ValidationException) {
            return null;
        }
    }
}
