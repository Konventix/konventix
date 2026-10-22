<?php

declare(strict_types=1);

namespace Konventix\Registration\Settlement;

use Illuminate\Support\Facades\DB;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Registration\Actions\Concerns\BuildsGrantPayload;
use Konventix\Registration\Actions\Concerns\LoadsRegistrationType;
use Konventix\Registration\Enums\RegistrationApproval;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Events\RegistrationAwaitingDeferredSettlement;
use Konventix\Registration\Models\Registration;

/**
 * Not an operation of its own (ADR-0015 step 2 R2): it only emits, from
 * inside `ApproveRegistration` and `RecordDeferredSettlementForRegistration`,
 * so it lives outside `src/Actions` and authorizes nothing.
 *
 * Tells the other modules that a registration holds its place while it
 * waits for a deferred payment (ADR-0071 point 3/4) — once approval no
 * longer stands in the way, the same precondition `RecordOrderPaidForRegistration`
 * applies to confirmation. Before that, a seat pick would hand an
 * unreviewed applicant a place.
 *
 * `awaitingSince` is the announce time: for a registration that needed review
 * that is the approval, not the moment the payer deferred (no column keeps
 * the latter) — the place is held from here on.
 *
 * Dispatched after the outermost commit with the ambient brand restored
 * (.ai/rules/src.md). The relation is loaded through `LoadsRegistrationType`
 * because this runs from a Commerce listener, possibly on the admin host
 * (#236).
 */
final class AnnounceAwaitingDeferredSettlement
{
    use BuildsGrantPayload;
    use LoadsRegistrationType;

    public function handle(Registration $registration): void
    {
        if ($registration->settlement_deferred_via === null) {
            return;
        }

        $registrationType = $this->registrationTypeOf($registration);

        $approvalSatisfied = $registrationType->approval === RegistrationApproval::None
            || $registration->status === RegistrationStatus::Approved;

        if (! $approvalSatisfied) {
            return;
        }

        $event = new RegistrationAwaitingDeferredSettlement(
            registrationId: $registration->id,
            brandId: $registration->brand_id,
            eventId: $registration->event_id,
            registrationTypeId: $registrationType->id,
            registrantUserId: $registration->registrant_user_id,
            provider: $registration->settlement_deferred_via,
            grants: $this->grantPayloadOf($registrationType, $registration),
            awaitingSince: now()->toIso8601String(),
            dueOn: $registration->settlement_deferred_due_on?->toDateString(),
        );

        $brand = app(BrandContext::class)->current();

        DB::afterCommit(static function () use ($event, $brand): void {
            if ($brand === null) {
                event($event);

                return;
            }

            app(BrandContext::class)->withBrand($brand, static function () use ($event): void {
                event($event);
            });
        });
    }
}
