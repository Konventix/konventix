<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One venue of an event, as the plan dialog and the editor header offer it
 * (#378). Read from Resources' own projection, never from Event.
 */
#[TypeScript]
final class PlanVenueOptionData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly bool $isPrimary,
    ) {}
}
