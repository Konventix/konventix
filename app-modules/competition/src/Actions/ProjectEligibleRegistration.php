<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use Konventix\Competition\Models\EligibleRegistration;
use Konventix\Competition\Models\ParticipantProfile;

/**
 * Maintains Competition's view of who may enter (D-CMP-05).
 *
 * Two writers for the live path because neither source event carries the
 * whole fact:
 * `RegistrationSubmitted` knows the registrant but not that they are
 * confirmed, and `RegistrationConfirmed` knows the confirmation but not the
 * registrant. Upserting on `registration_id` lets them arrive in either order
 * — which they will, since a queue makes no promises about ordering.
 *
 * **A tombstoned registrant is never written into `user_id`** (#336,
 * amended fix round 1). `submitted()` and `announced()` are the two writers
 * of `user_id`; both refuse a tombstoned id the same way
 * `Actions\ForgetPerson::forever()` does — null the reference on the
 * existing row and keep it, never delete it. The row's `registration_id`
 * still identifies a real registration, and Registration's own handler is
 * the one that tombstones *that*; this module must not disagree with
 * itself about whether the row exists depending on which of the two erasure
 * paths ran last. Nothing is created for a tombstoned id that `rowFor()`
 * would otherwise have to invent — a registration this module never
 * projected before the person was erased simply stays unprojected. Return
 * type is `?EligibleRegistration`: `null` when there was no row to null.
 */
final class ProjectEligibleRegistration
{
    public function submitted(string $registrationId, string $eventId, string $brandId, ?string $userId): ?EligibleRegistration
    {
        if ($userId !== null && ParticipantProfile::isErased($userId)) {
            return $this->forTombstone($registrationId, $brandId, confirmed: null);
        }

        $row = $this->rowFor($registrationId, $eventId, $brandId);

        $row->user_id = $userId;
        $row->save();

        return $row;
    }

    public function confirmed(string $registrationId, string $eventId, string $brandId): EligibleRegistration
    {
        $row = $this->rowFor($registrationId, $eventId, $brandId);

        $row->is_confirmed = true;
        $row->save();

        return $row;
    }

    /**
     * A cancelled or rejected registration no longer lets anybody in (final
     * review, part 2, I1). Neither `RegistrationCancelled` nor
     * `RegistrationRejected` carries a brand or an event, so the row is found
     * by `registration_id` alone, outside the brand scope — the way
     * Resources releases a cancelled registration's bookings. The row stays,
     * with its registrant, so a later announcement can restate it; only the
     * confirmation goes. A registration nobody projected has no row, and
     * then there is nothing to take back.
     */
    public function withdrawn(string $registrationId): void
    {
        EligibleRegistration::withoutBrandScope()
            ->where('registration_id', $registrationId)
            ->update(['is_confirmed' => false]);
    }

    /**
     * The backfill (`registration:announce-standing`): the registration's
     * registrant and whether it is confirmed *now*, both written, so a replay
     * brings a row to the registration's current state whatever the row said
     * before — or creates it, for a registration that never emitted its
     * events. For a tombstoned registrant, `is_confirmed` is still written
     * on the existing row (#336): the row keeps reflecting the
     * registration's current standing, only the person leaves it — the same
     * split `EligibleRegistration::userMayEnter()` already asks of every
     * other row (`user_id` matches *and* `is_confirmed`).
     */
    public function announced(string $registrationId, string $eventId, string $brandId, string $userId, bool $confirmed): ?EligibleRegistration
    {
        if (ParticipantProfile::isErased($userId)) {
            return $this->forTombstone($registrationId, $brandId, $confirmed);
        }

        $row = $this->rowFor($registrationId, $eventId, $brandId);

        $row->user_id = $userId;
        $row->is_confirmed = $confirmed;
        $row->save();

        return $row;
    }

    /**
     * A tombstoned id is never written into `user_id`, on an existing row or
     * a new one (#336, fix round 1): the row stays exactly as
     * `Actions\ForgetPerson::forever()` leaves it after an erasure — nulled,
     * not deleted — so the two paths that ever touch a tombstoned person's
     * eligibility row agree. Nothing is created here: a registration this
     * module never projected before the erasure has no row to null and gets
     * none invented for it. `$confirmed` is `null` from `submitted()`, which
     * never writes `is_confirmed` in the first place; `announced()` passes
     * the replayed standing through.
     */
    private function forTombstone(string $registrationId, string $brandId, ?bool $confirmed): ?EligibleRegistration
    {
        $row = EligibleRegistration::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('registration_id', $registrationId)
            ->first();

        if ($row === null) {
            return null;
        }

        $row->user_id = null;

        if ($confirmed !== null) {
            $row->is_confirmed = $confirmed;
        }

        $row->save();

        return $row;
    }

    private function rowFor(string $registrationId, string $eventId, string $brandId): EligibleRegistration
    {
        $row = EligibleRegistration::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('registration_id', $registrationId)
            ->first();

        if ($row !== null) {
            return $row;
        }

        $row = new EligibleRegistration([
            'registration_id' => $registrationId,
            'event_id' => $eventId,
        ]);
        // brand_id from the payload, not ambient context (ADR-0010).
        $row->forceFill(['brand_id' => $brandId]);

        return $row;
    }
}
