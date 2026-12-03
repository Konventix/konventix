<?php

declare(strict_types=1);

namespace Konventix\Registration\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use Konventix\Registration\Coupons\RegistrationCouponCodes;
use Konventix\Registration\Data\PriceDeclarationData;
use Konventix\Registration\Data\SubmitRegistrationData;
use Konventix\Registration\Enums\WaitlistState;
use Konventix\Registration\Events\WaitlistEntryQueued;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Models\WaitlistEntry;

/**
 * Puts a submission that hit an exhausted quota onto the type's waitlist
 * (D-REG-12): the whole submission queues (all-or-nothing matched
 * `SubmitRegistration::consumeQuotas()`), with the billing party
 * snapshotted for a verbatim later conversion. One live queue position
 * per registrant and type — re-joining while queued or offered is a
 * no-op returning the existing entry.
 *
 * The type's **price declaration is snapshotted here too** (D-0.8.2-2, #8):
 * a promotion happens days or weeks after the submission, and the
 * registrant pays what they saw when they joined the queue, not what the
 * type costs by then. The whole declaration travels — net amount, tax class
 * and the net-vs-gross display flag — because ADR-0017 makes it one value
 * object and splitting it is the "three loose columns" that ADR rejected;
 * `RequestSettlement` explains why the tax class belongs in the pin and why
 * pinning it freezes no law.
 *
 * **A row ticket type never queues** (#611, ADR-0090): the queue promises
 * one unit, a row ticket a whole empty row of its seats. The refusal is the
 * sold-out form error on `quantity`, so the controller's waitlist fallback
 * lands back on the form instead of on a queue.
 *
 * Re-joining does **not** re-snapshot: the existing entry is returned
 * untouched, so the queue position and its price are the same promise, made
 * once. A re-join after a price rise must not silently reprice the spot the
 * registrant already holds.
 */
final class JoinWaitlist implements AuthorizesRows, AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    /**
     * A person queues for themselves (addendum §2.2): the registrant is the
     * actor. A system actor passes.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        return $actor->type === ActorType::User
            && ($arguments['registrantUserId'] ?? $arguments[1] ?? null) === $actor->id;
    }

    public function handle(
        RegistrationType $registrationType,
        string $registrantUserId,
        SubmitRegistrationData $data,
    ): WaitlistEntry {
        // D-REG-12's queue promises one unit, a row ticket needs a whole
        // empty row (#611, ADR-0090): a sold-out row ticket is sold out, and
        // the form says so where the buyer chose the quantity.
        if ($registrationType->isRowTicket()) {
            throw ValidationException::withMessages([
                'quantity' => __('No row for this ticket is free any more.'),
            ]);
        }

        return DB::transaction(function () use ($registrationType, $registrantUserId, $data): WaitlistEntry {
            $existing = WaitlistEntry::query()
                ->where('registration_type_id', $registrationType->id)
                ->where('registrant_user_id', $registrantUserId)
                ->whereIn('state', [WaitlistState::Queued, WaitlistState::Offered])
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $entry = WaitlistEntry::create([
                'registration_type_id' => $registrationType->id,
                'event_id' => $registrationType->event_id,
                'registrant_user_id' => $registrantUserId,
                'state' => WaitlistState::Queued,
                'organization_name' => $data->organizationName,
                'billing_recipient_name' => $data->billingRecipientName,
                'billing_email' => $data->billingEmail,
                'billing_address_line' => $data->billingAddressLine,
                'billing_postal_code' => $data->billingPostalCode,
                'billing_city' => $data->billingCity,
                'billing_country_code' => $data->billingCountryCode,
                'billing_vat_id' => $data->billingVatId,
                // Null for a `free` type, which has no price at all rather
                // than a zero one (ADR-0017) — `RequestSettlement` never
                // runs for it.
                //
                // In the door phase (#823) it is the price the person saw —
                // fee included — and the conversion keeps promising exactly
                // that, never adding the fee on top.
                'price_declaration' => $registrationType->price_declaration === null ? null : new PriceDeclarationData(
                    $registrationType->unitAmountNetAt($registrationType->price_declaration->unitAmountNet),
                    $registrationType->price_declaration->taxClass,
                    $registrationType->price_declaration->display,
                ),
                'queued_at' => now(),
            ]);

            // Coupons spec §6 (#440): a queued invoice-type submission keeps
            // its codes, reserved against the entry for the one unit the
            // queue promises (D-REG-12) at the price it pins. Commerce moves
            // the reservation to the registration on conversion and releases
            // it when the offer expires. A re-join returned above reserves
            // nothing twice.
            if ($data->couponCodes !== [] && RegistrationCouponCodes::appliesTo($registrationType)) {
                RegistrationCouponCodes::reserve(
                    $registrationType,
                    $registrantUserId,
                    $data->couponCodes,
                    1,
                    registrationId: null,
                    waitlistEntryId: $entry->id,
                    price: $entry->price_declaration,
                );
            }

            event(new WaitlistEntryQueued(
                waitlistEntryId: $entry->id,
                registrationTypeId: $registrationType->id,
                eventId: $registrationType->event_id,
                brandId: $entry->brand_id,
                registrantUserId: $registrantUserId,
                queuedAt: $entry->queued_at->toIso8601String(),
            ));

            return $entry;
        });
    }
}
