<?php

declare(strict_types=1);

namespace Konventix\Registration\Actions;

use Illuminate\Support\Facades\Log;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;
use Konventix\Platform\Brands\BrandSlugs;
use Konventix\Platform\Observability\Metrics;
use Konventix\Registration\Models\Registration;

/**
 * Registration's one rule for a lapsed payable (ADR-0081, spec §3.4): a
 * confirmed registration whose cart line expired or whose legacy direct
 * order's payment window ran out stays confirmed and records the lapse in
 * `payable_lapsed_at`. Whichever path it lapsed on, the outcome is this one.
 * A new cart line for the registration clears the column again
 * (`RecordCartHoldOnLinePlaced`).
 *
 * `$trigger` is a closed set: a `CartHoldEnded` value,
 * `payment_window_expired` or `cancelled_unpaid`.
 *
 * System-only (ADR-0015 step 2 R7): dispatched as `registration:order-undone`
 * by the two order-undone listeners, called inside `CancelPendingRegistrationForCart`.
 */
final class RecordPayableLapsed implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public function handle(Registration $registration, string $trigger): void
    {
        $registration->forceFill(['payable_lapsed_at' => now()])->save();

        $this->report($registration, $trigger);
    }

    /**
     * Reporting half: how an operator learns that a confirmed seat outlived
     * its payable (#211's "geloggt und dem Operator gemeldet").
     *
     * A log line with the ids, and the counter this module already uses to
     * put an operational fact in front of an operator — Registration has a
     * metric catalogue (`Metrics\RegistrationMetrics`) and a panel on the
     * Sale dashboard, and no operator-notice topic of its own; inventing a
     * `registration.operations` template and topic to carry one fact would
     * be a new channel where an existing one answers the question. The
     * counter is recorded here rather than from a listener in
     * `Listeners/Metrics/` for the reason `ExpireCarts` gives for its own
     * operator notice: this is not an event anybody else needs, so it is
     * written where the fact is known instead of being announced first
     * (`Jobs\AdmitWaitingRoomBatch` and `MailQuota` record the same way).
     *
     * No alert rule. Nothing fails silently here — the registration is
     * exactly where the operator would want it, the money is an ordinary
     * open receivable, and a page that fires because somebody has not paid
     * yet is a pager nobody would keep. The panel says how often it
     * happens; the dunning ladder (ADR-0057 point 4) is what chases it.
     *
     * `BrandSlugs::of()` and not the brand id: a label is a bounded set
     * (`.ai/rules/observability.md`), and `Metrics` swallows a storage
     * failure and reports it, so nothing here can abort the sweep that
     * called it.
     */
    private function report(Registration $registration, string $trigger): void
    {
        Log::warning('A confirmed registration outlived the cart line holding its payment; left standing (#211).', [
            'registration_id' => $registration->id,
            'brand_id' => $registration->brand_id,
            'registration_type_id' => $registration->registration_type_id,
            'trigger' => $trigger,
        ]);

        app(Metrics::class)->increment('confirmed_registrations_kept_total', [
            'brand' => BrandSlugs::of($registration->brand_id),
            'trigger' => $trigger,
        ]);
    }
}
