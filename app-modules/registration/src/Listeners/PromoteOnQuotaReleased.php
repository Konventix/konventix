<?php

declare(strict_types=1);

namespace Konventix\Registration\Listeners;

use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Registration\Actions\PromoteFromWaitlist;
use Konventix\Registration\Events\QuotaReleased;
use Konventix\Registration\Models\Quota;

/**
 * Same-module trigger (D-REG-12): a released quota unit — cancellation,
 * rejection, or an expired offer — promotes the oldest queued waitlist
 * entry whose type can now be fully satisfied.
 *
 * The quota row supplies the brand id for the cross-context lookup
 * (`QuotaReleased`'s payload carries no brand — pre-waitlist shape kept
 * for compatibility; the row is authoritative anyway).
 *
 * Dispatches as `registration:waitlist-promote` (ADR-0015 step 2 §2.4); the dispatcher is
 * resolved in `handle()` (`.ai/rules/listeners.md`).
 */
final class PromoteOnQuotaReleased
{
    public function handle(QuotaReleased $event): void
    {
        $quota = Quota::withoutBrandScope()->find($event->quotaId);

        if ($quota === null) {
            return;
        }

        app(ActionDispatcher::class)
            ->as(Actor::system('registration:waitlist-promote'))
            ->dispatch(PromoteFromWaitlist::class, $event->quotaId, $quota->brand_id);
    }
}
