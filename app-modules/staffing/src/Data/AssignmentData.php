<?php

declare(strict_types=1);

namespace Konventix\Staffing\Data;

use Konventix\Staffing\Models\Assignment;
use Spatie\LaravelData\Data;

/**
 * An assignment as the token API answers a write on it: which person holds
 * which role of which shift, and in which state (`offered`, `accepted`,
 * `declined`, `released`, `completed`).
 */
final class AssignmentData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $shiftId,
        public readonly string $shiftRoleId,
        public readonly string $userId,
        public readonly string $state,
    ) {}

    public static function fromModel(Assignment $assignment): self
    {
        return new self($assignment->id, $assignment->shift_id, $assignment->shift_role_id, $assignment->user_id, $assignment->state->value);
    }
}
