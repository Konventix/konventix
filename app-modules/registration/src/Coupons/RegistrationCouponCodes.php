<?php

declare(strict_types=1);

namespace Konventix\Registration\Coupons;

use Illuminate\Validation\ValidationException;
use Konventix\Platform\Pricing\CouponQuote;
use Konventix\Platform\Pricing\CouponQuoteResult;
use Konventix\Registration\Data\PriceDeclarationData;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Models\RegistrationType;

/**
 * Registration's whole knowledge of coupons (coupons spec §6, #440): which
 * types take codes on the form (`invoice` only — the cart serves every
 * other), and the line a type's codes are priced against. Everything else —
 * whether a code exists, who may use it, what it takes off — is Commerce's
 * answer behind Platform's `CouponQuote`, resolved at call time like
 * `EndPriceCalculator` in `PublicOffers`.
 */
final class RegistrationCouponCodes
{
    public const int MAX_CODES = 5;

    public static function appliesTo(RegistrationType $type): bool
    {
        return $type->settlement === RegistrationSettlement::Invoice;
    }

    /**
     * The type's one line — what `RequestSettlement` would send, as scalars.
     * Empty for a type without a price declaration (nothing to discount).
     *
     * @return list<array{event_id: string, registration_type_id: string, quantity: int, unit_amount_net: numeric-string, tax_class: string, display: string}>
     */
    public static function linesFor(RegistrationType $type, int $quantity, ?PriceDeclarationData $price = null): array
    {
        $unitAmountNet = $price?->unitAmountNet;
        $price ??= $type->price_declaration;

        if ($price === null) {
            return [];
        }

        // #823: a fresh booking in the door phase pays the fee too, and the
        // quote must price what the settlement will. A pinned price (the
        // waitlist's) is what the registrant was promised and stays.
        $unitAmountNet ??= $type->unitAmountNetAt($price->unitAmountNet);

        return [[
            'event_id' => (string) $type->event_id,
            'registration_type_id' => (string) $type->getKey(),
            'quantity' => $quantity,
            'unit_amount_net' => $unitAmountNet,
            'tax_class' => $price->taxClass->value,
            'display' => $price->display->value,
        ]];
    }

    /**
     * @param  list<string>  $codes
     */
    public static function quote(RegistrationType $type, string $userId, array $codes, int $quantity): CouponQuoteResult
    {
        return app(CouponQuote::class)->quote((string) $type->brand_id, $userId, $codes, self::linesFor($type, $quantity));
    }

    /**
     * Holds the codes, or refuses the submission: a refusal is a
     * `couponCodes` form error, thrown inside the caller's transaction so
     * nothing the caller created survives it.
     *
     * @param  list<string>  $codes
     *
     * @throws ValidationException
     */
    public static function reserve(
        RegistrationType $type,
        string $userId,
        array $codes,
        int $quantity,
        ?string $registrationId,
        ?string $waitlistEntryId,
        ?PriceDeclarationData $price = null,
    ): void {
        $lines = self::linesFor($type, $quantity, $price);

        if ($codes === [] || $lines === []) {
            return;
        }

        $result = app(CouponQuote::class)->reserve((string) $type->brand_id, $userId, $codes, $lines, $registrationId, $waitlistEntryId);

        if ($result->ok) {
            return;
        }

        // One error per refused code (`couponCodes.0`, `couponCodes.1`, …):
        // Inertia's error bag keeps only the first message of a key, so a
        // list under `couponCodes` would show one refusal out of several.
        $messages = [];
        $index = 0;

        foreach ($result->refusals as $code => $message) {
            $messages['couponCodes.'.$index++] = $code.': '.$message;
        }

        throw ValidationException::withMessages(
            $messages === [] ? ['couponCodes' => __('These codes cannot be used here.')] : $messages,
        );
    }
}
