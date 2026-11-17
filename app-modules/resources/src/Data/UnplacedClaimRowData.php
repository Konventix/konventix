<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Illuminate\Support\Collection;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceClaim;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row of the console's "Seat claims" list (#279): an `UnplacedClaimData`
 * as the page shows it, with the link to the registration for a viewer who
 * may open registrations (null for one who may not). The token API's
 * `UnplacedClaimData` has no link and keeps its shape.
 */
#[TypeScript]
final class UnplacedClaimRowData extends Data
{
    /**
     * @param  list<string>  $categoryNames
     * @param  list<UnplacedClaimAdmissionData>  $admissions
     */
    public function __construct(
        public readonly string $id,
        public readonly string $registrationId,
        public readonly ?string $registrationUrl,
        public readonly ?string $registrantName,
        public readonly ?string $registrantUsername,
        public readonly int $quantity,
        #[LiteralTypeScriptType("'pick' | 'assign'")]
        public readonly string $seatingMode,
        public readonly array $categoryNames,
        public readonly ?string $createdAt,
        public readonly bool $partial,
        /** A row ticket is moved to a row, never seated place by place (ADR-0090). */
        public readonly bool $isRowTicket,
        #[DataCollectionOf(UnplacedClaimAdmissionData::class)]
        public readonly array $admissions,
    ) {}

    /**
     * @param  Collection<int, ResourceClaim>  $claims
     * @param  array{admissions: Collection<string, Collection<int, ResourceAdmission>>, names: array<string, array{name: string, email: string, username: string}>, typeNames: Collection<string, mixed>, held: Collection<string, mixed>}  $figures  `SeatAssignmentReader::unplacedFigures()`
     * @return list<self>
     */
    public static function ofClaims(Collection $claims, array $figures, bool $mayOpenRegistrations): array
    {
        $rows = [];

        foreach ($claims as $claim) {
            $claimData = UnplacedClaimData::ofClaim($claim, $figures['names'], $figures['typeNames'], $figures['held'], $figures['admissions'][$claim->id]);

            $rows[] = new self(
                id: $claimData->id,
                registrationId: $claimData->registrationId,
                registrationUrl: $mayOpenRegistrations ? route('admin.registrations.show', $claim->registration_id) : null,
                registrantName: $claimData->registrantName,
                registrantUsername: $claimData->registrantUsername,
                quantity: $claimData->quantity,
                seatingMode: $claimData->seatingMode,
                categoryNames: $claimData->categoryNames,
                createdAt: $claimData->createdAt,
                partial: $claimData->partial,
                isRowTicket: $claimData->isRowTicket,
                admissions: $claimData->admissions,
            );
        }

        return $rows;
    }
}
