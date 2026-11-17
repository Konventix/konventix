<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the console's registration page shows about the registration's seats
 * (`registration.admin.show` contribution, #279): every live claim, the seats
 * each holds and which actions the viewer may take. The capabilities are the
 * viewer's, asked of the dispatcher on the card's claim, so the card never offers a 403.
 */
#[TypeScript]
final class RegistrationSeatCardData extends Data
{
    public function __construct(
        /**
         * The buyer's name, for `PlaceClaimDialog`'s header.
         */
        public readonly ?string $registrantName,
        public readonly ?string $registrantUsername,
        public readonly bool $canMove,
        public readonly bool $canRelease,
        public readonly bool $canPlace,
        /** @var list<RegistrationSeatClaimData> */
        #[DataCollectionOf(RegistrationSeatClaimData::class)]
        public readonly array $claims = [],
    ) {}
}
