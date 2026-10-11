<?php

declare(strict_types=1);

namespace Konventix\Staffing\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One shift on the roster board (design §4.1).
 *
 * - `startsAt`/`endsAt` are ISO 8601 instants carrying the **event's** UTC
 *   offset, so the page shows venue time without knowing the zone rules.
 * - `dayId` is the programme day whose date the start falls on in the event
 *   timezone, null outside the calendar.
 * - `filled` counts accepted assignments, `required` sums the roles'
 *   headcounts.
 * - `coverage`: `cancelled`, `draft`, `full` (accepted ≥ required on every
 *   role), `pending` (outstanding offers would cover it), else `gap`.
 */
#[TypeScript]
final class RosterShiftData extends Data
{
    public const string COVERAGE_FULL = 'full';

    public const string COVERAGE_PENDING = 'pending';

    public const string COVERAGE_GAP = 'gap';

    public const string COVERAGE_DRAFT = 'draft';

    public const string COVERAGE_CANCELLED = 'cancelled';

    /**
     * @param  array<int, RosterRoleData>  $roles
     */
    public function __construct(
        public readonly string $id,
        public readonly string $teamId,
        public readonly string $title,
        public readonly string $startsAt,
        public readonly string $endsAt,
        public readonly ?string $dayId,
        #[LiteralTypeScriptType("'draft' | 'published' | 'cancelled'")]
        public readonly string $state,
        public readonly int $version,
        public readonly int $filled,
        public readonly int $required,
        #[LiteralTypeScriptType("'full' | 'pending' | 'gap' | 'draft' | 'cancelled'")]
        public readonly string $coverage,
        /** @var array<int, RosterRoleData> */
        #[DataCollectionOf(RosterRoleData::class)]
        public readonly array $roles,
    ) {}

    /**
     * The coverage rule of design §4.1, over the roles' live assignments.
     *
     * @param  array<int, RosterRoleData>  $roles
     */
    public static function coverageOf(string $state, array $roles): string
    {
        if ($state === 'cancelled') {
            return self::COVERAGE_CANCELLED;
        }

        if ($state === 'draft') {
            return self::COVERAGE_DRAFT;
        }

        // A published shift with no roles has nothing to staff yet: not covered.
        if ($roles === []) {
            return self::COVERAGE_GAP;
        }

        $full = true;
        $coveredWithOffers = true;
        $anyOffered = false;

        foreach ($roles as $role) {
            $accepted = 0;
            $offered = 0;

            foreach ($role->assignments as $assignment) {
                $assignment->state === 'accepted' ? $accepted++ : $offered++;
            }

            $anyOffered = $anyOffered || $offered > 0;
            $full = $full && $accepted >= $role->requiredHeadcount;
            $coveredWithOffers = $coveredWithOffers && $accepted + $offered >= $role->requiredHeadcount;
        }

        return match (true) {
            $full => self::COVERAGE_FULL,
            $anyOffered && $coveredWithOffers => self::COVERAGE_PENDING,
            default => self::COVERAGE_GAP,
        };
    }
}
