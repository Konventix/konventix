<?php

declare(strict_types=1);

namespace Konventix\Staffing\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One role of a roster shift with its live assignments (design §4.1).
 */
#[TypeScript]
final class RosterRoleData extends Data
{
    /**
     * @param  array<int, RosterAssignmentData>  $assignments
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $admissionRole,
        public readonly int $requiredHeadcount,
        /** @var array<int, RosterAssignmentData> */
        #[DataCollectionOf(RosterAssignmentData::class)]
        public readonly array $assignments,
    ) {}
}
