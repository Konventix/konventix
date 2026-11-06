<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Illuminate\Support\Collection;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceClaim;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * The claims of one event that need an organiser's hand, the unplaced ones
 * first by age (a row ticket whose confirmation found no row leads).
 */
final class UnplacedClaimsData extends Data
{
    /**
     * @param  list<UnplacedClaimData>  $claims
     */
    public function __construct(
        #[DataCollectionOf(UnplacedClaimData::class)]
        public readonly array $claims,
    ) {}

    /**
     * @param  Collection<int, ResourceClaim>  $claims
     * @param  array{admissions: Collection<string, Collection<int, ResourceAdmission>>, names: array<string, array{name: string, email: string, username: string}>, typeNames: Collection<string, mixed>, held: Collection<string, mixed>}  $figures  `SeatAssignmentReader::unplacedFigures()`
     */
    public static function ofClaims(Collection $claims, array $figures): self
    {
        return new self(array_values($claims->map(
            static fn (ResourceClaim $claim): UnplacedClaimData => UnplacedClaimData::ofClaim($claim, $figures['names'], $figures['typeNames'], $figures['held'], $figures['admissions'][$claim->id]),
        )->all()));
    }
}
