<?php

declare(strict_types=1);

namespace Konventix\Registration\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;
use Konventix\Registration\Enums\PaymentStatus;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Settlement\AnnounceAwaitingDeferredSettlement;

/**
 * The payer chose a deferred provider for this registration's order
 * (ADR-0071 point 3). `status` and `payment_status` stay what they are —
 * the confirmation gate is untouched and `OrderPaid` still confirms — and
 * `settlement_deferred_via` records the choice. The cart hold is over: the
 * order no longer lives in a cart clock, and the stamp would make the
 * registration mail tell the payer to hurry to a cart (#210).
 *
 * Announced once: on the first deferral, for a registration that is not
 * yet confirmed. A payer switching providers, or a reversed (confirmed)
 * registration being repaid, changes the record and nothing else.
 *
 * Scalars in, never the Commerce event (the listener unpacks it), and
 * `withoutBrandScope()` scoped to the payload's brand (ADR-0010).
 *
 * System-only (ADR-0015 step 2 R7): dispatched as `registration:order-deferred`
 * by the two deferred-settlement listeners.
 */
final class RecordDeferredSettlementForRegistration implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    /**
     * @var list<RegistrationStatus>
     */
    private const array RECORDABLE_STATES = [
        RegistrationStatus::Submitted,
        RegistrationStatus::Approved,
        RegistrationStatus::Confirmed,
    ];

    /**
     * @var list<RegistrationStatus>
     */
    private const array AWAITING_STATES = [
        RegistrationStatus::Submitted,
        RegistrationStatus::Approved,
    ];

    public function __construct(
        private readonly AnnounceAwaitingDeferredSettlement $announce,
    ) {}

    public function handle(string $registrationId, string $brandId, string $provider): ?Registration
    {
        return DB::transaction(function () use ($registrationId, $brandId, $provider): ?Registration {
            /** @var Registration|null $registration */
            $registration = Registration::withoutBrandScope()
                ->where('brand_id', $brandId)
                ->whereKey($registrationId)
                ->lockForUpdate()
                ->first();

            if (
                $registration === null
                || $registration->payment_status === PaymentStatus::Paid
                || ! in_array($registration->status, self::RECORDABLE_STATES, true)
            ) {
                return $registration;
            }

            $firstDeferral = $registration->settlement_deferred_via === null;

            $registration->forceFill([
                'settlement_deferred_via' => $provider,
                'cart_hold_expires_at' => null,
            ])->save();

            if ($firstDeferral && in_array($registration->status, self::AWAITING_STATES, true)) {
                $this->announce->handle($registration);
            }

            return $registration;
        });
    }
}
