<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One slot of the weekly on-call pattern as the grid editor shows it: ISO
 * weekday, `HH:MM` times on the roster's clock, and the people in it.
 */
#[TypeScript]
final class OnCallSlotData extends Data
{
    /**
     * @param  list<ChainMemberData>  $members
     */
    public function __construct(
        public readonly int $weekday,
        public readonly string $startsAt,
        public readonly string $endsAt,
        public readonly array $members,
    ) {}
}
