<?php

declare(strict_types=1);

namespace Konventix\Registration\Actions;

use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;
use Konventix\Registration\Enums\CartHoldEnded;
use Konventix\Registration\Enums\PaymentStatus;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Offers\AddOnBase;

/**
 * A cart line that dies — expired past its reservation, or removed by the
 * person shopping and never taken back — tells Registration to give up the
 * registration it was holding a spot for (ADR-0047 point 3), the same shape
 * `ExpireWaitlistOffers` already applies to an unclaimed offer.
 *
 * Takes scalars and this module's own enum, never a Commerce event or
 * model: the listener that calls this is the one place allowed to import
 * `Konventix\Commerce\Events\*` (ADR-0004).
 *
 * **The reason comes from the trigger (#220).** It used to be hard-coded
 * `cart_expired` however the line had died, and the listener never passed
 * the event type down — so a buyer who removed a line from a cart that was
 * still valid for another twenty minutes read "your reservation expired" in
 * the cancellation mail. `CartHoldEnded` is now a required argument — no default, so no
 * caller can mis-report a removal as an expiry by omission: the
 * listener maps `CartLineExpired` to `Expired` and `CartLineRemoved` to
 * `Removed`, its value is the `reason_code` written on the registration,
 * and `MailOnRegistrationCancelled` branches the mail on it.
 *
 * **A `confirmed` registration is left standing (#211, operator decision
 * 2026-09-22).** The guards used to be `payment_status !== Pending` and
 * "already cancelled", which quietly voided a confirmed registration whose
 * immediate payment happened to sit in a cart (ADR-0047 point 3) twenty
 * minutes after the buyer confirmed it. ADR-0057 point 5 says the opposite
 * in as many words: a confirmed registration stands until its deadline and
 * its `payment_status` tells the truth — the two fields are independent
 * (ADR-0005) precisely so that a lapsed payment window does not throw a
 * confirmed person out. Submitted and approved registrations keep expiring
 * as they always did. The case is logged and counted rather than passed
 * over in silence (`RecordPayableLapsed`, the one rule for a lapsed payable,
 * ADR-0081): it means somebody holds a seat and owes money, which is
 * a receivable for the operator to chase, not an error.
 *
 * Idempotent: a registration already paid, or already cancelled, is left
 * alone — a second `CartLineExpired`/`CartLineRemoved` for the same
 * registration (a replay, or both events somehow firing) does nothing on
 * its second run. `withoutBrandScope()` because this runs from a queue
 * worker with no ambient brand context (`app-modules-src.md`).
 *
 * System-only (ADR-0015 step 2 R7): dispatched as `registration:cart-line-gone`
 * by `CancelPendingRegistrationOnCartLineGone`.
 */
final class CancelPendingRegistrationForCart implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public function __construct(
        private readonly CancelRegistration $cancelRegistration,
        private readonly RecordPayableLapsed $recordPayableLapsed,
    ) {}

    public function handle(string $brandId, string $registrationId, CartHoldEnded $reason): void
    {
        $registration = Registration::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('id', $registrationId)
            ->first();

        if ($registration === null) {
            return;
        }

        if ($registration->payment_status !== PaymentStatus::Pending) {
            return;
        }

        if ($registration->status === RegistrationStatus::Cancelled) {
            return;
        }

        if ($registration->status === RegistrationStatus::Confirmed) {
            $this->recordPayableLapsed->handle($registration, $reason->value);

            return;
        }

        $this->cancelRegistration->handle(
            $registration,
            cancelledByUserId: $registration->registrant_user_id,
            reasonCode: $reason->value,
        );

        $this->cancelOrphanedAddOns($registration, $reason);
    }

    /**
     * #821: the ticket an unpaid add-on ("+1 Tisch") was bought with left
     * the cart. With no other place of the person at the event (`AddOnBase`),
     * their add-ons of that event still waiting in the cart go with it — the
     * same cancellation, so Commerce takes their lines out of the cart too
     * (`WithdrawRegistrationPayable`). A paid add-on is never touched.
     */
    private function cancelOrphanedAddOns(Registration $cancelled, CartHoldEnded $reason): void
    {
        $userId = $cancelled->registrant_user_id;

        if ((bool) RegistrationType::withoutBrandScope()->whereKey($cancelled->registration_type_id)->value('is_addon')) {
            return;
        }

        if (AddOnBase::exists($userId, $cancelled->event_id, except: (string) $cancelled->getKey())) {
            return;
        }

        $addOns = Registration::withoutBrandScope()
            ->where('brand_id', $cancelled->brand_id)
            ->where('event_id', $cancelled->event_id)
            ->where('registrant_user_id', $userId)
            ->where('status', RegistrationStatus::Submitted)
            ->where('payment_status', PaymentStatus::Pending)
            ->whereHas('registrationType', fn ($type) => $type->withoutGlobalScopes()->where('is_addon', true))
            ->get();

        foreach ($addOns as $addOn) {
            $this->cancelRegistration->handle($addOn, cancelledByUserId: $userId, reasonCode: $reason->value);
        }
    }
}
