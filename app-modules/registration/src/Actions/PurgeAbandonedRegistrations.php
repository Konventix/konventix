<?php

declare(strict_types=1);

namespace Konventix\Registration\Actions;

use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;
use Konventix\Registration\Events\RegistrationPurged;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\WaitlistEntry;

/**
 * Deletes the registrations of abandoned checkouts once they are old enough
 * (D-CHK-06): a cart hold ended them (`cart_expired` / `cart_line_removed`)
 * and nobody paid, confirmed or invoiced them. Commerce deletes the order
 * and cart on its own schedule; this is Registration's half, and it
 * announces `RegistrationPurged` so the read models in other modules drop
 * their rows (ADR-0004).
 *
 * **What it can never delete.** The selection is `Registration::abandonedCheckout()`:
 * cancelled for a cart reason, `confirmed_at` empty, `invoiced_at` empty and
 * `payment_status` neither paid nor overdue. Registration cannot see
 * admissions (ADR-0004), but an admission is only ever issued by
 * `RegistrationConfirmed`, and `confirmed_at` is never cleared again — so a
 * registration that matches has no admission, no invoice and no settled
 * payment. The row is re-read under lock inside its own transaction with the
 * same selection, so one that changed since the scan is left alone.
 *
 * Thirty days is `RETENTION_DAYS`, longer than Commerce's seven-day payment
 * reconciliation window (`PENDING_MAX_AGE_DAYS`): money that arrives late for
 * an abandoned order is matched long before its registration disappears.
 *
 * Idempotent: a deleted row is no longer selected. Cross-brand, hence
 * `withoutBrandScope()`.
 *
 * System-only (ADR-0015): dispatched as `registration:purge-abandoned` by
 * its scheduled command.
 */
final class PurgeAbandonedRegistrations implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public const int RETENTION_DAYS = 30;

    public function handle(): int
    {
        $cutoff = now()->subDays(self::RETENTION_DAYS);
        $purged = 0;

        $ids = Registration::withoutBrandScope()
            ->abandonedCheckout()
            ->where('registrations.cancelled_at', '<', $cutoff)
            ->pluck('registrations.id');

        foreach ($ids as $id) {
            if ($this->purge((string) $id, $cutoff)) {
                $purged++;
            }
        }

        return $purged;
    }

    private function purge(string $id, DateTimeInterface $cutoff): bool
    {
        return DB::transaction(function () use ($id, $cutoff): bool {
            $registration = Registration::withoutBrandScope()
                ->abandonedCheckout()
                ->where('registrations.cancelled_at', '<', $cutoff)
                ->whereKey($id)
                ->lockForUpdate()
                ->first();

            if ($registration === null) {
                return false;
            }

            // A converted waitlist entry only remembers which registration it
            // became; the pointer must not dangle.
            WaitlistEntry::withoutBrandScope()
                ->where('converted_registration_id', $registration->id)
                ->update(['converted_registration_id' => null]);

            // Amendments, reductions, assertions and unit receipts cascade.
            $registration->delete();

            event(new RegistrationPurged(
                registrationId: $registration->id,
                brandId: $registration->brand_id,
                eventId: $registration->event_id,
                purgedAt: now()->toIso8601String(),
            ));

            return true;
        });
    }
}
