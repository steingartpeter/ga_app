<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Input;
use App\Domain\Shared\ValidationException;

/** A listán nem szereplő kolli adatai. Csomag nélkül talált áruhoz a jogosult gyűjtőcsomagot vesz fel. */
final readonly class ManualPackage
{
    public string $number;
    /** @var list<string> cikkszámok vagy vonalkódok */
    public array $itemCodes;
    public ?string $invoiceNumber;
    public ?string $type;

    /** @param list<string> $itemCodes */
    public function __construct(string $number, array $itemCodes = [], ?string $invoiceNumber = null, ?string $type = null)
    {
        if (count($itemCodes) > 1000) {
            throw new ValidationException(ErrorCode::InvalidInput, 'Egy kolliban legfeljebb 1000 tétel vehető fel.');
        }
        $this->number = Input::text($number, 'Kolliazonosító');
        $this->itemCodes = array_map(
            static fn (string $code): string => Input::text($code, 'Cikk'),
            array_values($itemCodes),
        );
        $this->invoiceNumber = $invoiceNumber === null ? null : Input::text($invoiceNumber, 'Számlaszám');
        $this->type = $type === null ? null : Input::text($type, 'Kolli típusa');
    }

    /** @return list<mixed> a kérés lenyomatához */
    public function toPayload(): array
    {
        return [$this->number, $this->itemCodes, $this->invoiceNumber, $this->type];
    }
}
