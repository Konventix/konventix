<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Illuminate\Support\Collection;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceClaim;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * A seat claim that needs an organiser's hand (#279): not placed yet, or
 * placed with fewer seats than people. Names the buyer and the ticket holders:
 * personal data. A row ticket is moved to a row, never seated place by place
 * (ADR-0090).
 */
final class UnplacedClaimData extends Data
{
    /**
     * @param  list<string>  $categoryNames
     * @param  list<UnplacedClaimAdmissionData>  $admissions
     */
    public function __construct(
        public readonly string $id,
        public readonly string $registrationId,
        public readonly ?string $registrantName,
        public readonly ?string $registrantUsername,
        public readonly int $quantity,
        public readonly string $seatingMode,
        public readonly array $categoryNames,
        public readonly ?string $createdAt,
        public readonly bool $partial,
        public readonly bool $isRowTicket,
        #[DataCollectionOf(UnplacedClaimAdmissionData::class)]
        public readonly array $admissions,
    ) {}

    /**
     * @param  array<string, array{name: string, email: string, username: string}>  $names
     * @param  Collection<string, mixed>  $typeNames
     * @param  Collection<string, mixed>  $held
     * @param  Collection<int, ResourceAdmission>  $admissions
     */
    public static function ofClaim(ResourceClaim $claim, array $names, Collection $typeNames, Collection $held, Collection $admissions): self
    {
        return new self(
            id: $claim->id,
            registrationId: $claim->registration_id,
            registrantName: $claim->registrant_user_id === null
                ? null
                : ($names[$claim->registrant_user_id]['name'] ?? substr($claim->registrant_user_id, -8)),
            registrantUsername: $claim->registrant_user_id === null ? null : ($names[$claim->registrant_user_id]['username'] ?? null),
            quantity: $claim->quantity,
            seatingMode: $claim->seating_mode->value,
            categoryNames: array_map(
                static fn (string $id): string => (string) ($typeNames[$id] ?? substr($id, -8)),
                $claim->resource_type_ids,
            ),
            createdAt: $claim->created_at?->toIso8601String(),
            partial: $claim->state === ClaimState::Placed && (int) ($held[$claim->id] ?? 0) < $claim->quantity,
            isRowTicket: $claim->isRowClaim(),
            admissions: array_values($admissions->map(static fn (ResourceAdmission $admission): UnplacedClaimAdmissionData => new UnplacedClaimAdmissionData(
                id: $admission->id,
                holderName: $admission->holder_user_id === null
                    ? null
                    : ($names[$admission->holder_user_id]['name'] ?? substr($admission->holder_user_id, -8)),
                holderUsername: $admission->holder_user_id === null ? null : ($names[$admission->holder_user_id]['username'] ?? null),
            ))->all()),
        );
    }
}
