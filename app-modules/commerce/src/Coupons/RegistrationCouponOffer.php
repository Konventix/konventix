<?php

declare(strict_types=1);

namespace Konventix\Commerce\Coupons;

use Konventix\Platform\Operators\OperatorSettings;
use RuntimeException;

/**
 * Commerce's props for Registration's `registration.coupons` slot (coupons
 * spec §6), one slot and one component with three modes. `field`: the code
 * field and "Available for you" on an invoice-settled type's form. `hint`:
 * an instant type is charged through the cart, where codes are entered, so
 * the form only names the signed-in person's own codes that fit this event
 * and type. `none` renders nothing — any other settlement, a guest, a
 * person without a fitting code, and a brand with no usable shareable code
 * and no personal code for this person shows no field at all (D-CPN-14).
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

        $settlement = $context['settlement'] ?? null;

        if ($brandId === '' || ! in_array($settlement, ['invoice', 'instant'], true)) {
            return ['mode' => 'none'];
        }

        $available = $userId === '' ? [] : $this->offers->personalFor($brandId, $userId, new CouponSubject(
            eventId: is_string($context['eventId'] ?? null) ? $context['eventId'] : null,
            registrationTypeId: is_string($context['registrationTypeId'] ?? null) ? $context['registrationTypeId'] : null,
            productId: null,
            variantId: null,
        ));

        if ($settlement === 'instant') {
            return $available === [] ? ['mode' => 'none'] : ['mode' => 'hint', 'available' => $available];
        }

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
