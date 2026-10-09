<?php

declare(strict_types=1);

namespace Konventix\Commerce\Coupons;

use Konventix\Commerce\Actions\ReserveRegistrationCouponRedemptions;
use Konventix\Commerce\Enums\CouponRefusal;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Tax\TaxCalculator;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Models\Scopes\BrandScope;
use Konventix\Platform\Operators\OperatorSettings;
use Konventix\Platform\Pricing\CouponQuote;
use Konventix\Platform\Pricing\CouponQuoteResult;
use RuntimeException;

/**
 * Commerce's answer to Platform's `CouponQuote` (coupons spec §6, #440): the
 * invoice-type form previews and reserves through the very
 * `ValidateCouponCode`, `CouponPricer` and `TaxCalculator` the cart uses, so
 * the form, the cart and the invoice can only ever agree.
 *
 * No billing party exists on the form — a registrant is a consumer until the
 * order says otherwise (ADR-0030) — so the preview prices without reverse
 * charge; the order is priced again at placement with the real party, which
 * is what the invoice shows. Codes are validated one after the other in the
 * order given, each against the ones already accepted (rules 1 and
 * `not_combinable`), and the minimum order compares against the total
 * before any code (rule 7).
 *
 * Writes go through `ReserveRegistrationCouponRedemptions` on the
 * dispatcher (the registrant is the actor). `bind`, not `singleton`, for the
 * reason `TaxCalculatorEndPrices` gives.
 */
final class CommerceCouponQuote implements CouponQuote
{
    public function __construct(
        private readonly ValidateCouponCode $validator,
        private readonly CouponPricer $pricer,
        private readonly TaxCalculator $taxCalculator,
        private readonly OperatorSettings $operatorSettings,
        private readonly ActionDispatcher $dispatcher,
        private readonly CouponMissLimiter $misses,
    ) {}

    public function quote(string $brandId, string $userId, array $codes, array $lines): CouponQuoteResult
    {
        return $this->evaluate($brandId, $userId, $codes, $lines)['result'];
    }

    public function reserve(
        string $brandId,
        string $userId,
        array $codes,
        array $lines,
        ?string $registrationId,
        ?string $waitlistEntryId,
    ): CouponQuoteResult {
        $evaluation = $this->evaluate($brandId, $userId, $codes, $lines);

        if (! $evaluation['result']->ok || $evaluation['codes'] === []) {
            return $evaluation['result'];
        }

        /** @var array<string, CouponRefusal> $refused */
        $refused = $this->dispatcher->dispatch(
            ReserveRegistrationCouponRedemptions::class,
            $brandId,
            $userId,
            $evaluation['codes'],
            $evaluation['amounts'],
            $evaluation['currency'],
            $registrationId,
            $waitlistEntryId,
        );

        if ($refused === []) {
            return $evaluation['result'];
        }

        return new CouponQuoteResult(
            ok: false,
            refusals: array_map(fn (CouponRefusal $refusal): string => $refusal->message(), $refused),
            discountGross: '0.00',
            totalGross: $evaluation['baseTotalGross'],
        );
    }

    /**
     * @param  list<string>  $codes
     * @param  list<array{event_id: string, registration_type_id: string, quantity: int, unit_amount_net: numeric-string, tax_class: string, display: string}>  $lines
     * @return array{result: CouponQuoteResult, codes: list<CouponCode>, amounts: array<string, array{net: string, gross: string}>, currency: string, baseTotalGross: string}
     */
    private function evaluate(string $brandId, string $userId, array $codes, array $lines): array
    {
        $codes = array_values(array_unique(array_filter(
            array_map(CouponCode::normalize(...), $codes),
            fn (string $code): bool => $code !== '',
        )));

        try {
            $smallBusinessScheme = $this->operatorSettings->sellerForBrand($brandId)->smallBusinessScheme;
            $currency = $this->operatorSettings->currencyForBrand($brandId);
        } catch (RuntimeException) {
            $refusals = array_fill_keys($codes, __('Coupons cannot be used for this registration.'));

            return ['result' => new CouponQuoteResult(false, $refusals, '0.00', '0.00'), 'codes' => [], 'amounts' => [], 'currency' => '', 'baseTotalGross' => '0.00'];
        }

        $taxLines = array_map(fn (array $line): array => [
            'label' => '',
            'quantity' => (int) $line['quantity'],
            'unit_amount_net' => $line['unit_amount_net'],
            'tax_class' => (string) $line['tax_class'],
        ], $lines);

        $base = $this->taxCalculator->calculate($taxLines, $smallBusinessScheme, null, null);

        /** @var list<PricedLine> $priced */
        $priced = [];
        /** @var array<string, string> $rates */
        $rates = [];

        foreach ($lines as $index => $line) {
            $key = 'line-'.$index;
            $rates[$key] = $base->lines[$index]->taxRate;
            $priced[] = new PricedLine(
                key: $key,
                position: $index + 1,
                unitAmountNet: $line['unit_amount_net'],
                quantity: (int) $line['quantity'],
                taxRate: $base->lines[$index]->taxRate,
                display: $line['display'] === 'net' ? 'net' : 'gross',
                subject: new CouponSubject(
                    eventId: (string) $line['event_id'],
                    registrationTypeId: (string) $line['registration_type_id'],
                    productId: null,
                    variantId: null,
                ),
            );
        }

        /** @var list<Coupon> $applied */
        $applied = [];
        /** @var list<CouponCode> $appliedCodes */
        $appliedCodes = [];
        /** @var array<string, string> $refusals */
        $refusals = [];

        foreach ($codes as $code) {
            // Spec §12: a locked-out account has no code looked up at all.
            if ($this->misses->lockedForSeconds($userId) > 0) {
                $refusals[$code] = $this->misses->message($userId);

                continue;
            }

            $check = $this->validator->check($brandId, $code, $userId, $priced, $applied, $base->totalGross);

            if (! $check->isValid()) {
                if ($check->refusal === CouponRefusal::Unknown) {
                    $this->misses->miss($userId);
                }

                $refusals[$code] = ($check->refusal ?? CouponRefusal::Unknown)->message();

                continue;
            }

            $check->coupon->loadMissing(['targets' => fn ($query) => $query->withoutGlobalScope(BrandScope::class)]);
            $applied[] = $check->coupon;
            $appliedCodes[] = $check->code;
        }

        $pricing = $this->pricer->price($priced, $applied);

        $final = $this->taxCalculator->calculate(
            array_map(fn (array $line, int $index): array => [
                ...$line,
                'discount_net' => $pricing->discountNetFor('line-'.$index),
            ], $taxLines, array_keys($taxLines)),
            $smallBusinessScheme,
            null,
            null,
        );

        return [
            'result' => new CouponQuoteResult(
                ok: $refusals === [],
                refusals: $refusals,
                discountGross: bcsub($base->totalGross, $final->totalGross, 2),
                totalGross: $final->totalGross,
            ),
            'codes' => $appliedCodes,
            'amounts' => $this->amountsPerCoupon($pricing, $rates),
            'currency' => $currency,
            'baseTotalGross' => $base->totalGross,
        ];
    }

    /**
     * @param  array<string, string>  $rates  line key => tax rate
     * @return array<string, array{net: string, gross: string}>
     */
    private function amountsPerCoupon(CouponPricing $pricing, array $rates): array
    {
        $amounts = [];

        foreach ($pricing->allocations as $allocation) {
            $amounts[$allocation->couponId] ??= ['net' => '0.00', 'gross' => '0.00'];
            $amounts[$allocation->couponId]['net'] = bcadd($amounts[$allocation->couponId]['net'], $allocation->discountNet, 2);
            $amounts[$allocation->couponId]['gross'] = bcadd(
                $amounts[$allocation->couponId]['gross'],
                bcround(bcmul($allocation->discountNet, bcadd('1', bcdiv($rates[$allocation->lineKey] ?? '0', '100', 4), 4), 4), 2),
                2,
            );
        }

        return $amounts;
    }
}
