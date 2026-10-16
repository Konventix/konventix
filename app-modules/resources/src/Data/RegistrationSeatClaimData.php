<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Konventix\Resources\Enums\SeatingMode;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One live seat claim of a registration on the console card (#480): the
 * original claim or an amendment's, with its own seats and the tickets
 * `PlaceClaimDialog` may offer for it.
 */
#[TypeScript]
final class RegistrationSeatClaimData extends Data
{
    public function __construct(
        public readonly string $claimId,
        public readonly string $claimState,
        public readonly int $quantity,
        public readonly SeatingMode $seatingMode,
        public readonly bool $isAmendment,
        /** @var list<RegistrationSeatRowData> */
        #[DataCollectionOf(RegistrationSeatRowData::class)]
        public readonly array $seats,
        /** @var list<RegistrationSeatTicketData> */
        #[DataCollectionOf(RegistrationSeatTicketData::class)]
        public readonly array $admissions = [],
    ) {}
}
