<?php

declare(strict_types=1);

namespace Konventix\Commerce\Coupons;

use Konventix\Platform\Operators\OperatorSettings;
use RuntimeException;

/**
 * Commerce's props for Registration's `registration.coupons` slot (coupons
 * spec §6): the code field and "Available for you" on an invoice-settled
 * type's form. `mode: none` renders nothing — any other type takes its
 * codes in the cart (Task 13 adds the instant-type hint here), and a brand
 * with no usable shareable code and no personal code for this person shows
 * no field at all (D-CPN-14).
 */
final class RegistrationCouponOffer
{
    public const int MAX_CODES = 5;

    public function __construct(
        private readonly CouponOffers $offers,
        private readonly OperatorSettings $operatorSettings,
    ) {}

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function propsFor(array $context): array
    {
        $brandId = is_string($context['brandId'] ?? null) ? $context['brandId'] : '';
        $userId = is_string($context['userId'] ?? null) ? $context['userId'] : '';

        if ($brandId === '' || ($context['settlement'] ?? null) !== 'invoice') {
            return ['mode' => 'none'];
        }

        $available = $userId === '' ? [] : $this->offers->personalFor($brandId, $userId, new CouponSubject(
            eventId: is_string($context['eventId'] ?? null) ? $context['eventId'] : null,
            registrationTypeId: is_string($context['registrationTypeId'] ?? null) ? $context['registrationTypeId'] : null,
            productId: null,
            variantId: null,
        ));
        $showField = $this->offers->brandHasShareableCodes($brandId);

        if (! $showField && $available === []) {
            return ['mode' => 'none'];
        }

        try {
            $currency = $this->operatorSettings->currencyForBrand($brandId);
        } catch (RuntimeException) {
            return ['mode' => 'none'];
        }

        return [
            'mode' => 'field',
            'showField' => $showField,
            'available' => $available,
            'previewUrl' => (string) ($context['previewUrl'] ?? ''),
            'inviteToken' => is_string($context['inviteToken'] ?? null) ? $context['inviteToken'] : null,
            'currency' => $currency,
            'maxCodes' => self::MAX_CODES,
        ];
    }
}
