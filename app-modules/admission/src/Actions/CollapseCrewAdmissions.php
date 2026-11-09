<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Enums\LabelJobKind;
use Konventix\Admission\Enums\LabelJobStatus;
use Konventix\Admission\Events\AdmissionRevoked;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\BadgeSetting;
use Konventix\Admission\Models\EntranceDeltaEntry;
use Konventix\Admission\Models\LabelJob;
use Konventix\Admission\Support\CollapsedCrewTickets;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;

/**
 * Brings the live crew tickets of one person and event down to one, valid for
 * the whole event (D-CRW-01, #661). Before #661 a crew member got a ticket per
 * shift, each with a window; this is the one place that turns that into the
 * single ticket, for the migration command, for {@see IssueCrewAdmission} when
 * it meets such a person, and for the account merge, which can bring two of a
 * person's tickets together.
 *
 * **Which one stays** is chosen to disturb the person least, in this order:
 *
 * 1. one that holds a ticket lock (a tournament entry rests on it, and revoking
 *    it would take the person out of the tournament, ADR-0085);
 * 2. one with a standing check-in (the person is inside on it);
 * 3. one whose QR code was ever minted, `token_issued_at` set, the earliest of
 *    them (the code the person may have saved or printed; when several were
 *    minted, the oldest in circulation is the likeliest);
 * 4. one with a first label already queued or printed;
 * 5. the oldest ticket, then the lowest id.
 *
 * What the door sees: each duplicate is revoked like any ticket (a `revoked`
 * delta entry for that admission id, `AdmissionRevoked` after commit, reason
 * `crew_duplicate`); the survivor is not touched at the door and keeps working.
 * The person is not "thrown out": their hub access moves to the surviving
 * ticket (`EndHubAccessOnAdmissionRevoked`), and nothing is mailed. What is left
 * is that a person who saved a duplicate's QR code finds that one refused and
 * has to open their ticket page for the surviving code.
 *
 * A printed first label of a duplicate moves to the survivor (unless the
 * survivor has its own), so the survivor's first check-in does not print a
 * second badge for a person who already wears one; so do the person's label
 * switches. Every revoked ticket stays as a row, with its check-ins.
 *
 * Idempotent: a person with one whole-event ticket changes nothing. Locks the
 * person and event first (advisory, per transaction), so a concurrent issue and
 * a collapse cannot both decide.
 *
 * ADR-0015 step 2 (R7): system actor only (`SystemOnly`).
 */
final class CollapseCrewAdmissions implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public const string REASON_DUPLICATE = 'crew_duplicate';

    /**
     * Serialises everything that decides about one person's crew tickets at an
     * event, for the rest of the surrounding transaction.
     */
    public static function lockPerson(string $brandId, string $eventId, string $userId): void
    {
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['crew-ticket:'.$brandId.':'.$eventId.':'.$userId]);
    }

    /**
     * @throws \LogicException when the person has no live crew ticket to keep
     */
    public function handle(string $brandId, string $eventId, string $userId): CollapsedCrewTickets
    {
        return DB::transaction(function () use ($brandId, $eventId, $userId): CollapsedCrewTickets {
            self::lockPerson($brandId, $eventId, $userId);

            /** @var Collection<int, Admission> $live */
            $live = Admission::withoutBrandScope()
                ->crew()
                ->where('brand_id', $brandId)
                ->where('event_id', $eventId)
                ->where('holder_user_id', $userId)
                ->whereIn('state', [AdmissionState::Issued->value, AdmissionState::Assigned->value])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($live->isEmpty()) {
                throw new \LogicException('The person has no live crew ticket to keep.');
            }

            $survivor = $this->choose($live);
            $windowCleared = false;

            // The whole event: no window on the ticket that stays (D-CRW-01).
            if ($survivor->valid_from !== null || $survivor->valid_until !== null) {
                $survivor->forceFill(['valid_from' => null, 'valid_until' => null])->save();
                $windowCleared = true;
            }

            $revoked = [];
            $carried = 0;
            $duplicates = $live->where('id', '!=', $survivor->id);

            // Said before the revocation releases them: a duplicate that holds
            // a lock loses its tournament entry (ADR-0085), which no re-run undoes.
            $lockedRevoked = DB::table('admission_locks')->whereIn('admission_id', $duplicates->pluck('id')->all())
                ->distinct()->pluck('admission_id')->map(static fn (mixed $id): string => (string) $id)->values()->all();

            foreach ($duplicates as $duplicate) {
                $carried += $this->carryOver($duplicate, $survivor);
                $this->revoke($duplicate);
                $revoked[] = $duplicate->id;
            }

            return new CollapsedCrewTickets($survivor->refresh(), $revoked, $windowCleared, $carried, array_values($lockedRevoked));
        });
    }

    /**
     * @param  Collection<int, Admission>  $live
     */
    private function choose(Collection $live): Admission
    {
        if ($live->count() === 1) {
            /** @var Admission $only */
            $only = $live->first();

            return $only;
        }

        $ids = $live->map(static fn (Admission $admission): string => (string) $admission->getKey())->all();

        $locked = DB::table('admission_locks')->whereIn('admission_id', $ids)->pluck('admission_id')->flip();
        $checkedIn = DB::table('check_ins')->whereIn('admission_id', $ids)
            ->where('direction', 'in')->where('result', 'accepted')->whereNull('cancelled_at')
            ->distinct()->pluck('admission_id')->flip();
        $labelled = LabelJob::withoutBrandScope()->whereIn('admission_id', $ids)
            ->where('kind', LabelJobKind::First)
            ->whereIn('status', [LabelJobStatus::Pending, LabelJobStatus::Fetched, LabelJobStatus::Printed])
            ->distinct()->pluck('admission_id')->flip();

        /** @var Admission $best */
        $best = $live->sort(function (Admission $a, Admission $b) use ($locked, $checkedIn, $labelled): int {
            $byFlag = static fn (Collection $set, Admission $x): int => $set->has($x->id) ? 0 : 1;

            return [$byFlag($locked, $a), $byFlag($checkedIn, $a), $a->token_issued_at === null ? 1 : 0, $a->token_issued_at?->getTimestamp() ?? 0, $byFlag($labelled, $a), $a->created_at?->getTimestamp() ?? 0, $a->id]
                <=> [$byFlag($locked, $b), $byFlag($checkedIn, $b), $b->token_issued_at === null ? 1 : 0, $b->token_issued_at?->getTimestamp() ?? 0, $byFlag($labelled, $b), $b->created_at?->getTimestamp() ?? 0, $b->id];
        })->first();

        return $best;
    }

    /**
     * The printed first label and the label switches of a duplicate follow the
     * person to the surviving ticket, where the survivor has none of its own.
     *
     * @return int labels carried over
     */
    private function carryOver(Admission $duplicate, Admission $survivor): int
    {
        $carried = 0;

        $survivorHasFirst = LabelJob::withoutBrandScope()
            ->where('admission_id', $survivor->id)
            ->where('kind', LabelJobKind::First)
            ->where('medium', 'label')
            ->whereNotIn('status', [LabelJobStatus::Expired, LabelJobStatus::Failed])
            ->exists();

        if (! $survivorHasFirst) {
            $carried = LabelJob::withoutBrandScope()
                ->where('admission_id', $duplicate->id)
                ->where('kind', LabelJobKind::First)
                ->where('medium', 'label')
                ->where('status', LabelJobStatus::Printed)
                ->update(['admission_id' => $survivor->id]);
        }

        if (! BadgeSetting::withoutBrandScope()->where('admission_id', $survivor->id)->exists()) {
            BadgeSetting::withoutBrandScope()->where('admission_id', $duplicate->id)->update(['admission_id' => $survivor->id]);
        }

        return $carried;
    }

    private function revoke(Admission $duplicate): void
    {
        $duplicate->forceFill(['state' => AdmissionState::Revoked])->save();

        $entry = new EntranceDeltaEntry([
            'event_id' => $duplicate->event_id,
            'admission_id' => $duplicate->id,
            'kind' => EntranceDeltaEntry::KIND_REVOKED,
        ]);
        // brand_id from the admission, not ambient context (ADR-0010).
        $entry->forceFill(['brand_id' => $duplicate->brand_id])->save();

        AfterCommit::dispatch(new AdmissionRevoked(
            admissionId: $duplicate->id,
            registrationId: null,
            eventId: $duplicate->event_id,
            brandId: $duplicate->brand_id,
            revokedByUserId: null,
            reasonCode: self::REASON_DUPLICATE,
            revokedAt: now()->toIso8601String(),
        ));
    }
}
