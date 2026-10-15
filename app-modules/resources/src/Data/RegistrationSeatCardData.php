<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Konventix\Resources\Enums\SeatingMode;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the console's registration page shows about the registration's seats
 * (`registration.admin.show` contribution, #279): the live claim, the seats
 * it holds and which actions the viewer may take. The capabilities are the
 * viewer's, asked of the Gate by name, so the card never offers a 403.
 */
#[TypeScript]
final class RegistrationSeatCardData extends Data
{
    public function __construct(
        public readonly ?string $claimId,
        public readonly string $claimState,
        public readonly int $quantity,
        public readonly SeatingMode $seatingMode,
        /** @var list<RegistrationSeatRowData> */
        #[DataCollectionOf(RegistrationSeatRowData::class)]
        public readonly array $seats,
        public readonly bool $canMove,
        public readonly bool $canRelease,
        public readonly bool $canPlace,
        /**
         * What `PlaceClaimDialog` needs besides the claim id: the buyer's name
         * and one entry per non-revoked ticket, so "Platzieren" builds the
         * same rows as the unplaced page.
         */
        public readonly ?string $registrantName = null,
        /** @var list<RegistrationSeatTicketData> */
        #[DataCollectionOf(RegistrationSeatTicketData::class)]
        public readonly array $admissions = [],
    ) {}
}
