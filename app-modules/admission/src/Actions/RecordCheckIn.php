<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Konventix\Admission\Enums\CheckInRejectionReason;
use Konventix\Admission\Enums\CheckInResult;
use Konventix\Admission\Enums\ReentryPolicy;
use Konventix\Admission\Events\AdmissionCheckedIn;
use Konventix\Admission\Events\CheckInRejected;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDeltaEntry;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Models\EntranceEventProfile;
use Konventix\Admission\Support\EvaluateAdmissionValidity;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;

/**
 * The shared check-in core (attendee-list design §3.1, D-ATT-08): every
 * admission-level check and the one writer of `check_ins`.
 *
 * The door reaches it through `RecordScan`, once the token has verified and
 * the admission is resolved and locked; the console reaches it without a
 * token at all. Both write the same row and raise the same event, so every
 * consumer of `AdmissionCheckedIn` — presence, the hub, Commerce's refund
 * block, Registration's door verification, Competition's door presence —
 * reacts to a console check-in exactly as to a scan.
 *
 * The checks keep `RecordScan`'s order, which mirrors what an offline device
 * can decide for itself (ADR-0033): outside every event day, then the
 * token's day scope, then admission validity, then re-entry. Keeping the
 * server in the device's order is what makes both give the same reason code.
 *
 * `AdmissionCheckedIn` and `CheckInRejected` are dispatched synchronously
 * inside the transaction, as they always were at the door, so that what must
 * be true of a scan is true or rolled back with it (#718). Only one
 * listener is deliberately atomic: Commerce's refund-block projection
 * (`ProjectCheckInOnAdmissionCheckedIn`, ADR-0037), because a committed scan
 * the refund guard has not heard of would let a used ticket be refunded.
 * Everything else follows the commit and cannot fail a scan: Admission's
 * presence projection and label job, Registration's door verification and
 * Competition's door presence are queued `afterCommit`, and the rejection
 * metric is written after the commit and reported if it fails. The door
 * treats a failed scan as a refusal (ADR-0033), so none of those may be able
 * to turn an accepted scan into one.
 *
 * ADR-0015 step 2 (R7): reached only from inside another Action (`->handle()`) or
 * dispatched by a listener or command as its named system actor; nobody may
 * run it as an operation of their own (`SystemOnly`).
 */
final class RecordCheckIn implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public function __construct(
        private readonly EvaluateAdmissionValidity $evaluateValidity,
    ) {}

    /**
     * The caller holds the admission's row lock. The brand is the
     * admission's own.
     *
     * `$admittedDayIds` is the token's day scope and `[]` means every day,
     * with the same reading as `AdmissionTokenPayload::admitsOnDay()`. The
     * console passes nothing: an admission stores no day restriction.
     *
     * `$conditionsChecked` is what was decided about the holder's entry
     * conditions (ADR-0066 §6.4): `[{key, outcome}]`. It rides on an accepted
     * check-in and on `AdmissionCheckedIn`, never on a rejection, and it
     * changes nothing about the decision — which is why it is read after
     * every other check rather than before any of them. An answer may carry
     * `source`: `type` (the default, ADR-0066) or `event` (an event-wide
     * check, D-ENT-05); event answers stay on the row and out of the event.
     *
     * `$operatorUserId` / `$operatorLabel` are the name tag, already resolved
     * by `OperatorAttribution`; a rejected row records them too.
     *
     * @param  list<array{key: string, outcome: string, source?: 'type'|'event'}>  $conditionsChecked
     * @param  list<string>  $admittedDayIds
     */
    public function handle(
        Admission $admission,
        string $eventId,
        string $clientScanId,
        CarbonInterface $at,
        ?Checkpoint $checkpoint = null,
        ?EntranceDevice $device = null,
        string $direction = 'in',
        array $conditionsChecked = [],
        ?string $actorUserId = null,
        array $admittedDayIds = [],
        ?string $operatorUserId = null,
        ?string $operatorLabel = null,
    ): CheckIn {
        $brandId = $admission->brand_id;

        return DB::transaction(function () use ($admission, $brandId, $eventId, $clientScanId, $at, $checkpoint, $device, $direction, $conditionsChecked, $actorUserId, $admittedDayIds, $operatorUserId, $operatorLabel): CheckIn {
            // Idempotent per `client_scan_id` — a device replaying its buffer
            // after reconnecting is the normal case offline, not an edge case.
            $existing = CheckIn::withoutBrandScope()
                ->where('brand_id', $brandId)
                ->where('client_scan_id', $clientScanId)
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $profile = EntranceEventProfile::withoutBrandScope()
                ->where('brand_id', $brandId)
                ->where('event_id', $eventId)
                ->first();

            $day = $profile?->dayCovering($at);
            $dayId = $day['day_id'] ?? null;

            // A calendar that exists but has no day for this moment is a
            // rejection: an admission is valid *on a day* (D-ADM-04), and a
            // scan at 3am between days has no day to be valid on. An event
            // with no calendar at all is not day-scoped, so it passes.
            //
            // **Crew is exempt** (D-CRW-01, #661): a crew member has entry to
            // the event, not to its programme days, and arrives before the
            // doors open (build-up) and leaves after they close. A crew ticket
            // is the one with no registration. Everything below still applies,
            // a revoked crew ticket included.
            if ($profile !== null && ($profile->days ?? []) !== [] && $dayId === null && $admission->registration_id !== null) {
                return $this->reject($brandId, $eventId, $admission->id, null, $clientScanId, $at, $checkpoint, $device, $direction, CheckInRejectionReason::OutsideEventDay, $actorUserId, operatorUserId: $operatorUserId, operatorLabel: $operatorLabel);
            }

            if (! $this->admitsOnDay($admittedDayIds, $dayId)) {
                return $this->reject($brandId, $eventId, $admission->id, $dayId, $clientScanId, $at, $checkpoint, $device, $direction, CheckInRejectionReason::NotValidOnThisDay, $actorUserId, operatorUserId: $operatorUserId, operatorLabel: $operatorLabel);
            }

            if (! $this->evaluateValidity->handle($admission, $at)) {
                return $this->reject($brandId, $eventId, $admission->id, $dayId, $clientScanId, $at, $checkpoint, $device, $direction, CheckInRejectionReason::AdmissionNotValid, $actorUserId, operatorUserId: $operatorUserId, operatorLabel: $operatorLabel);
            }

            // An event with no projected profile yet is not day-scoped and
            // carries no policy, so unlimited is the reading that keeps the
            // door open (ADR-0033).
            //
            // **Crew is exempt from the re-entry rule** (D-CRW-01, operator
            // 2026-11-05): a crew ticket is entry to the whole event, so a crew
            // member may step out and come back under `once_only` and
            // `once_per_day` alike (a second arrival outside the event days
            // included, which lands on `dayId = null`). Every check-in is still
            // recorded, a revoked ticket is still refused above, and guests keep
            // the rule. An offline door learns who is crew from the delta's
            // `crew_admissions`; one that has not synced applies the rule as before.
            $policy = $profile === null || $admission->registration_id === null
                ? ReentryPolicy::Unlimited
                : $profile->reentry_policy;

            if ($direction === 'in' && ! $policy->admitsAgain($this->acceptedDayIds($brandId, $admission->id), $dayId)) {
                return $this->reject($brandId, $eventId, $admission->id, $dayId, $clientScanId, $at, $checkpoint, $device, $direction, CheckInRejectionReason::ReentryNotPermitted, $actorUserId, operatorUserId: $operatorUserId, operatorLabel: $operatorLabel);
            }

            return $this->accept($admission, $brandId, $eventId, $dayId, $clientScanId, $at, $checkpoint, $device, $direction, $conditionsChecked, $actorUserId, $operatorUserId, $operatorLabel);
        });
    }

    /**
     * The single writer of a rejected check-in. A rejection is recorded, not
     * thrown: the Admission backlog asks for a full accepted/rejected audit
     * trail, and door staff need the reason preserved. A rejected row never
     * carries condition outcomes — a person who is not being let in is not
     * being asked for a document either.
     */
    public function reject(
        string $brandId,
        string $eventId,
        ?string $admissionId,
        ?string $dayId,
        string $clientScanId,
        CarbonInterface $at,
        ?Checkpoint $checkpoint,
        ?EntranceDevice $device,
        string $direction,
        CheckInRejectionReason $reason,
        ?string $actorUserId = null,
        ?string $operatorUserId = null,
        ?string $operatorLabel = null,
    ): CheckIn {
        $checkIn = $this->record(
            brandId: $brandId,
            admissionId: $admissionId,
            registrationId: null,
            holderUserId: null,
            dayId: $dayId,
            clientScanId: $clientScanId,
            scannedAt: $at,
            checkpoint: $checkpoint,
            device: $device,
            direction: $direction,
            result: CheckInResult::Rejected,
            reason: $reason,
            actorUserId: $actorUserId,
            operatorUserId: $operatorUserId,
            operatorLabel: $operatorLabel,
            conditionsChecked: null,
        );

        event(new CheckInRejected(
            checkInId: $checkIn->id,
            admissionId: $admissionId,
            eventId: $eventId,
            brandId: $brandId,
            checkpointId: $checkpoint?->id,
            reasonCode: $reason->value,
            scannedAt: $at->toIso8601String(),
        ));

        return $checkIn;
    }

    /**
     * `AdmissionCheckedIn` is the contract Registration reads: it carries the
     * ADR-0066 answers in their original `{key, outcome}` shape. Event-wide
     * answers (`source: event`) belong to the row alone.
     *
     * @param  list<array{key: string, outcome: string, source?: string}>  $conditionsChecked
     * @return list<array{key: string, outcome: string}>
     */
    private function typeAnswers(array $conditionsChecked): array
    {
        $answers = [];

        foreach ($conditionsChecked as $answer) {
            if (($answer['source'] ?? 'type') === 'type') {
                $answers[] = ['key' => $answer['key'], 'outcome' => $answer['outcome']];
            }
        }

        return $answers;
    }

    /**
     * `AdmissionTokenPayload::admitsOnDay()`, restated over a plain list so
     * the console can ask it without a token.
     *
     * @param  list<string>  $admittedDayIds
     */
    private function admitsOnDay(array $admittedDayIds, ?string $dayId): bool
    {
        if ($admittedDayIds === []) {
            return true;
        }

        return $dayId !== null && in_array($dayId, $admittedDayIds, true);
    }

    /**
     * Event-day ids of prior accepted entries. `null` entries (an event with
     * no calendar) are preserved rather than filtered — `once_per_day` on an
     * event without days then behaves as once-only, which is the safe reading.
     *
     * @return list<string|null>
     */
    private function acceptedDayIds(string $brandId, string $admissionId): array
    {
        $ids = CheckIn::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('admission_id', $admissionId)
            ->standing()
            ->where('direction', 'in')
            ->pluck('event_day_id')
            ->all();

        return array_values(array_map(
            fn (mixed $id): ?string => $id === null ? null : (string) $id,
            $ids,
        ));
    }

    /**
     * @param  list<array{key: string, outcome: string, source?: 'type'|'event'}>  $conditionsChecked
     */
    private function accept(
        Admission $admission,
        string $brandId,
        string $eventId,
        ?string $dayId,
        string $clientScanId,
        CarbonInterface $scannedAt,
        ?Checkpoint $checkpoint,
        ?EntranceDevice $device,
        string $direction,
        array $conditionsChecked,
        ?string $actorUserId,
        ?string $operatorUserId,
        ?string $operatorLabel,
    ): CheckIn {
        $checkIn = $this->record(
            brandId: $brandId,
            admissionId: $admission->id,
            registrationId: $admission->registration_id,
            holderUserId: $admission->holder_user_id,
            dayId: $dayId,
            clientScanId: $clientScanId,
            scannedAt: $scannedAt,
            checkpoint: $checkpoint,
            device: $device,
            direction: $direction,
            result: CheckInResult::Accepted,
            reason: null,
            actorUserId: $actorUserId,
            operatorUserId: $operatorUserId,
            operatorLabel: $operatorLabel,
            conditionsChecked: $conditionsChecked === [] ? null : $conditionsChecked,
        );

        // Feed the delta so every other device learns this admission is now
        // checked in — the cross-device duplicate check ADR-0033 buys with
        // Option C, bounded by the refresh interval rather than instant.
        if ($direction === 'in') {
            $entry = new EntranceDeltaEntry([
                'event_id' => $eventId,
                'admission_id' => $admission->id,
                'kind' => EntranceDeltaEntry::KIND_CHECKED_IN,
            ]);
            $entry->forceFill(['brand_id' => $brandId])->save();
        }

        event(new AdmissionCheckedIn(
            checkInId: $checkIn->id,
            admissionId: $admission->id,
            // ADR-0037's prerequisite — Commerce blocks refunds on this.
            registrationId: $admission->registration_id,
            eventId: $eventId,
            brandId: $brandId,
            eventDayId: $dayId,
            checkpointId: $checkpoint?->id,
            direction: $direction,
            scannedAt: $scannedAt->toIso8601String(),
            conditionsChecked: $this->typeAnswers($conditionsChecked),
        ));

        return $checkIn;
    }

    /**
     * @param  list<array{key: string, outcome: string, source?: 'type'|'event'}>|null  $conditionsChecked
     */
    private function record(
        string $brandId,
        ?string $admissionId,
        ?string $registrationId,
        ?string $holderUserId,
        ?string $dayId,
        string $clientScanId,
        CarbonInterface $scannedAt,
        ?Checkpoint $checkpoint,
        ?EntranceDevice $device,
        string $direction,
        CheckInResult $result,
        ?CheckInRejectionReason $reason,
        ?string $actorUserId,
        ?string $operatorUserId,
        ?string $operatorLabel,
        ?array $conditionsChecked,
    ): CheckIn {
        $checkIn = new CheckIn([
            'admission_id' => $admissionId,
            'registration_id' => $registrationId,
            'holder_user_id' => $holderUserId,
            'checkpoint_id' => $checkpoint?->id,
            'device_id' => $device?->id,
            'event_day_id' => $dayId,
            'direction' => $direction,
            'result' => $result,
            'reason_code' => $reason?->value,
            'scanned_at' => $scannedAt,
            'synced_at' => now(),
            'client_scan_id' => $clientScanId,
            'actor_user_id' => $actorUserId,
            'operator_user_id' => $operatorUserId,
            'operator_label' => $operatorLabel,
            'conditions_checked' => $conditionsChecked,
        ]);
        // brand_id from the payload, not ambient context (ADR-0010).
        $checkIn->forceFill(['brand_id' => $brandId])->save();

        return $checkIn;
    }
}
