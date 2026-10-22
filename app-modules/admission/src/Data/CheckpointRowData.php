<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One door on the Checkpoints tab (entrance PWA design §4.3). `deletable`
 * mirrors `Actions\DeleteCheckpoint`'s rule (no device, no check-in) so the
 * button can be disabled; the action still decides. `handsOverPickups` says
 * the door is a pickup point (ADR-0087 point 6).
 */
#[TypeScript]
final class CheckpointRowData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly int $deviceCount,
        public readonly int $checkInCount,
        public readonly bool $deletable,
        public readonly bool $handsOverPickups,
    ) {}
}
