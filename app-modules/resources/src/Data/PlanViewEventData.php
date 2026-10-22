<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row of the plan view's event chooser (D-RES-04): an event that has a
 * published plan, how many, and — only when the console spans more than one
 * brand — the brand's name, so two events called the same are told apart.
 */
#[TypeScript]
final class PlanViewEventData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly ?string $brandName,
        public readonly int $plans,
    ) {}
}
