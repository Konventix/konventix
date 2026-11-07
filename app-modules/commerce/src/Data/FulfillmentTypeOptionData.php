<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Enums\FulfillmentType;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** A fulfillment type in the product editor's picker, and whether the editor may offer it (F5b). */
#[TypeScript]
final class FulfillmentTypeOptionData extends Data
{
    public function __construct(
        public readonly FulfillmentType $value,
        public readonly bool $selectable,
    ) {}

    /** @return list<self> every case, in declaration order */
    public static function ofCases(): array
    {
        $options = [];

        foreach (FulfillmentType::cases() as $case) {
            $options[] = new self($case, $case->isSelectable());
        }

        return $options;
    }
}
