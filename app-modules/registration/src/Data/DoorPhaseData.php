<?php

declare(strict_types=1);

namespace Konventix\Registration\Data;

use Konventix\Platform\Data\EndPriceData;
use Konventix\Registration\Models\RegistrationType;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The door phase of an offer as a visitor sees it (#823, "Abendkasse"): from
 * `startsAt` on, a fresh booking pays `feeNet` more per unit. Carried by
 * `PublicOfferData` and `RegistrationFormData` beside the price, and null for
 * a type with no door fee — a phase that only switches payment methods shows
 * nothing a buyer needs to read.
 *
 * `startsAt` is an ISO-8601 instant, printed in the reader's own zone by the
 * page. `inPhase` is the server's answer *now*, so the page needs no clock of
 * its own; the caches holding it expire on the start
 * (`PublicOffers::ttlFor()`), and in the phase the offer's `price` and
 * `endPrice` already include the fee. `feeEndPrice` is what the fee alone
 * costs, computed by Commerce like `endPrice` (the same pass, the same
 * display basis), so the browser does no arithmetic on money (#3). Null where
 * no end price could be computed; the page then prints the net `feeNet`.
 */
#[TypeScript]
final class DoorPhaseData extends Data
{
    public function __construct(
        public readonly string $startsAt,
        public readonly string $feeNet,
        public readonly bool $inPhase,
        public readonly ?EndPriceData $feeEndPrice = null,
    ) {}

    public static function ofType(RegistrationType $type, ?EndPriceData $feeEndPrice = null): ?self
    {
        $fee = $type->doorFeeNet();

        if ($type->door_starts_at === null || $fee === null) {
            return null;
        }

        return new self(
            startsAt: $type->door_starts_at->toIso8601String(),
            feeNet: $fee,
            inPhase: $type->inDoorPhase(),
            feeEndPrice: $feeEndPrice,
        );
    }
}
