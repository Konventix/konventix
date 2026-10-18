<?php

declare(strict_types=1);

namespace Konventix\Registration\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Registration\Actions\SubmitRegistration;
use Konventix\Registration\Data\SubmitRegistrationData;
use Konventix\Registration\Enums\WaitlistState;
use Konventix\Registration\Queries\MyWaitlistOfferQuery;

/**
 * Claims a waitlist offer (D-REG-12): the signed link from the offer mail
 * lands here. The route carries `signed` middleware (expiry = the offer's
 * own), plus `auth` — and the claimant must BE the queued registrant, a
 * link is not transferable: `MyWaitlistOfferQuery` holds only the reader's
 * own entry, so a forwarded link answers 404 (ADR-0015 step 2 R4, §5 #1).
 *
 * Conversion recreates the submission from the entry's snapshot through
 * `SubmitRegistration` with the quota-consumption skip (the units are
 * already held by the offer).
 */
final class WaitlistController
{
    public function claim(string $entry, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $dispatcher->query(MyWaitlistOfferQuery::class, $entry)->firstOrFail();

        abort_unless($model->state === WaitlistState::Offered, 410, __('This offer is no longer open.'));
        abort_if($model->offer_expires_at?->isPast() ?? true, 410, __('This offer has expired.'));

        $type = $model->registrationType()->firstOrFail();

        $dispatcher->dispatch(
            SubmitRegistration::class,
            $type,
            $model->registrant_user_id,
            new SubmitRegistrationData(
                organizationName: $model->organization_name,
                billingRecipientName: $model->billing_recipient_name,
                billingEmail: $model->billing_email,
                billingAddressLine: $model->billing_address_line,
                billingPostalCode: $model->billing_postal_code,
                billingCity: $model->billing_city,
                billingCountryCode: $model->billing_country_code,
                billingVatId: $model->billing_vat_id,
            ),
            fromWaitlist: $model,
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Your spot is confirmed — registration submitted.')]);

        return to_route('registration.show', ['event_ulid' => $model->event_id, 'type' => $model->registration_type_id]);
    }
}
