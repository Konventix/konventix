<?php

declare(strict_types=1);

namespace Konventix\Registration\Data;

use Konventix\Registration\Enums\RegistrationVisibility;
use Konventix\Registration\Models\RegistrationType;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One registration type as the `ticket-stats` editor offers it: its name
 * and, because the block may name a type that is reachable by link or
 * invitation only, how visible it is, so the operator sees what they are
 * about to put on a public page.
 */
#[TypeScript]
final class TicketStatsEditorTypeData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $eventId,
        public readonly string $name,
        public readonly RegistrationVisibility $visibility,
    ) {}

    public static function ofType(RegistrationType $type): self
    {
        return new self(
            id: $type->id,
            eventId: $type->event_id,
            name: $type->name,
            visibility: $type->visibility,
        );
    }
}
