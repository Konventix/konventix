<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One published plan the block editor offers (D-RES-07): which event it
 * belongs to, what it is called, the floor it is, and whether its event may
 * be named on a public page yet — the editor says so, because a block on an
 * unlisted event shows nothing.
 */
#[TypeScript]
final class PublicSeatplanEditorPlanData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $eventId,
        public readonly string $name,
        public readonly ?string $floorLabel,
        public readonly bool $eventListed,
    ) {}
}
