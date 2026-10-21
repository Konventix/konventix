<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Competition\Enums\CompetitionStatus;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One competition on the demand overview of an event (D-CMP-45): how many
 * entries stand and how many are still short, how many people that is, how
 * many say they would play, and how full the limit is.
 *
 * `entriesComplete` counts `registered` and `checked_in` entrants,
 * `entriesIncomplete` the rosters that are still short and hold a slot all
 * the same (§5.4). `players` counts distinct people on those rosters.
 * `interested` is the length of the public interested list. `utilisation`
 * is slot holders against `maxEntrants` in whole percent, null without a
 * limit, and may exceed 100: the limit is soft (`EnterCompetition`).
 *
 * The two window instants are ISO-8601, rendered in the reader's zone by the
 * page.
 */
#[TypeScript]
final class CompetitionDemandRowData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $disciplineName,
        public readonly CompetitionStatus $status,
        public readonly int $teamSize,
        public readonly int $entriesComplete,
        public readonly int $entriesIncomplete,
        public readonly int $players,
        public readonly int $interested,
        public readonly ?int $maxEntrants,
        public readonly ?int $utilisation,
        public readonly ?string $signupOpensAt,
        public readonly ?string $signupClosesAt,
    ) {}
}
