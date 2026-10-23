<?php

declare(strict_types=1);

namespace Konventix\Event\Data\Blocks;

use Konventix\Event\Blocks\EventHeroBlock;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\Ulid;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Stored payload of the `event-hero` static-page block: the event's ULID and
 * the "Show capacity" switch. Everything the Vue component renders — name,
 * wall-clock schedule, venue city, the capacity percentage — is computed
 * server-side by {@see EventHeroBlock::resolve()} into
 * {@see EventHeroResolvedData}, never handed to the frontend as a raw model.
 *
 * `showCapacity` (D-EVT-16, #623) is off by default and a stored block that
 * predates it has no such key: the default reads it as false, so no data
 * migration is needed and an old payload validates and saves unchanged in
 * meaning.
 */
#[TypeScript]
final class EventHeroBlockData extends Data
{
    public function __construct(
        #[Required, Ulid]
        public readonly string $eventId,
        public readonly bool $showCapacity = false,
    ) {}
}
