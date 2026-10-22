<?php

declare(strict_types=1);

namespace Konventix\Competition\Data\Blocks;

use Konventix\Competition\Enums\SignupState;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One competition as a page-builder block shows it (D-CMP-46): the key facts
 * of the public tournament list — discipline, format, team size, start —
 * plus the state of its signup and the dates that state is read from.
 *
 * `entrants` is the number of entries holding a slot, the same number the
 * tournament list prints, against `maxEntrants` (utilisation). The dates are
 * instants; the block prints them on the event's clock (ADR-0027). `url` is
 * the competition's page, relative to the brand's host. Nothing here names a
 * person.
 */
#[TypeScript]
final class CompetitionCardData extends Data
{
    public function __construct(
        public readonly string $slug,
        public readonly string $name,
        public readonly string $url,
        public readonly string $disciplineName,
        public readonly int $teamSize,
        public readonly ?string $format,
        public readonly SignupState $state,
        public readonly int $entrants,
        public readonly ?int $maxEntrants,
        public readonly ?string $signupOpensAt,
        public readonly ?string $signupClosesAt,
        public readonly ?string $startsAt,
    ) {}
}
