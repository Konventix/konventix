<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The orga's placement of one registration (#279): which place goes to
 * which ticket (`admissionId`), or just the places for a registration-level
 * claim (`admissionId` null), plus the tickets whose seat is freed
 * (`releaseAdmissionIds`). `PlaceClaimForOperator` refuses a placement with
 * neither and checks the claim's quantity; eligibility and availability
 * are its inner Actions' job.
 */
#[TypeScript]
final class OperatorPlacementData extends Data
{
    /**
     * @param  list<array{admissionId: ?string, placeId: string}>  $assignments
     * @param  list<string>  $releaseAdmissionIds
     */
    public function __construct(
        /** @var list<array{admissionId: ?string, placeId: string}> */
        public readonly array $assignments,
        /** @var list<string> tickets whose seat in this claim is freed (needs release-bookings) */
        public readonly array $releaseAdmissionIds = [],
    ) {}

    /**
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return [
            'assignments' => ['present', 'array'],
            'assignments.*.placeId' => ['required', 'ulid', 'distinct'],
            'assignments.*.admissionId' => ['nullable', 'ulid'],
            'releaseAdmissionIds' => ['array'],
            'releaseAdmissionIds.*' => ['ulid', 'distinct'],
        ];
    }
}
