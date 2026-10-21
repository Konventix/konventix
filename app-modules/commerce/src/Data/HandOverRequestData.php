<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\Validation\ArrayType;
use Spatie\LaravelData\Attributes\Validation\BooleanType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Data;

/**
 * The pickup console's handover form (F5d, D-COM-24, D-COM-33): a quantity
 * per line and the confirmation that the person collecting is old enough,
 * which `HandOverLines` demands for any line marked 16 or 18. Inbound only,
 * so no `#[TypeScript]`.
 */
final class HandOverRequestData extends Data
{
    public function __construct(
        /** @var list<HandOverLineData> */
        #[Required, ArrayType, Max(200), DataCollectionOf(HandOverLineData::class)]
        public readonly array $lines,

        #[BooleanType]
        public readonly bool $ageConfirmed = false,
    ) {}

    /**
     * The units to give out now, by order line; a line with none is left out.
     *
     * @return array<string, int>
     */
    public function quantities(): array
    {
        $quantities = [];

        foreach ($this->lines as $line) {
            if ($line->quantity > 0) {
                $quantities[$line->orderLineId] = ($quantities[$line->orderLineId] ?? 0) + $line->quantity;
            }
        }

        return $quantities;
    }
}
