<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Platform\Data\SponsorDisplayData;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row of an event's tournament list (design §10): "discipline, format,
 * team size, status, entrants/limit, starts at". `format` is the first
 * stage's, null for a competition that has none yet. `sponsors` is at most
 * the first three of the competition's visible sponsors, `moreSponsors` the
 * rest's count, `hasPrizes` whether it lists any prize (competition sponsors
 * and prizes design §5).
 */
#[TypeScript]
final class TournamentCardData extends Data
{
    public function __construct(
        public readonly string $slug,
        public readonly string $name,
        public readonly string $disciplineName,
        public readonly ?string $format,
        public readonly int $teamSize,
        public readonly CompetitionStatus $status,
        public readonly int $entrants,
        public readonly ?int $maxEntrants,
        public readonly ?string $startsAt,

        /** @var array<int, SponsorDisplayData> */
        #[DataCollectionOf(SponsorDisplayData::class)]
        public readonly array $sponsors = [],
        public readonly int $moreSponsors = 0,
        public readonly bool $hasPrizes = false,
    ) {}
}
