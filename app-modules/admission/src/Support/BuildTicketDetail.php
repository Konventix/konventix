<?php

declare(strict_types=1);

namespace Konventix\Admission\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Konventix\Admission\Data\AttendeeRowData;
use Konventix\Admission\Data\BadgeIssuanceRowData;
use Konventix\Admission\Data\CheckInHistoryRowData;
use Konventix\Admission\Data\LabelStationOptionData;
use Konventix\Admission\Data\TicketDetailData;
use Konventix\Admission\Data\TicketDoorCheckData;
use Konventix\Admission\Documents\A6BadgeSource;
use Konventix\Admission\Enums\CheckInRejectionReason;
use Konventix\Admission\Enums\CheckInResult;
use Konventix\Admission\Enums\CheckpointKind;
use Konventix\Admission\Labels\BadgePolicy;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\BadgeIssuance;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Models\Person;
use Konventix\Admission\Models\RegistrationSummary;

/**
 * One ticket for the ticket detail page (attendee-list design §4.4, #329),
 * assembled for an admission `Queries\AttendeeTicketQuery` has found. It
 * returns Data, not a builder, so it is no Query (guard rule 1); the
 * controller runs the Query first, then this (addendum R12).
 *
 * Runs on the admin host, where `BrandScope` reads nothing, so every
 * brand-owned read names the admission's own brand explicitly
 * (`.ai/rules/app-modules-src.md`). A fixed handful of queries whatever the
 * history's length: the rows, then their checkpoints, devices and people in
 * one `whereIn` each (`Model::shouldBeStrict()`).
 *
 * Whether the ticket can be checked in or out is the attendee list's rule,
 * not a copy of it: `LatestAcceptedCheckIn` on the event day that covers
 * `$now`, `AttendeeRowData::admits()`, and `OwedChecks` for that day.
 */
final class BuildTicketDetail
{
    /**
     * @param  list<LabelStationOptionData>  $labelStations
     */
    public function build(Admission $admission, CarbonInterface $now, bool $canPrintBadge, array $labelStations = []): TicketDetailData
    {
        $brandId = $admission->brand_id;

        $rows = CheckIn::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('admission_id', $admission->id)
            ->orderBy('scanned_at')
            ->orderBy('id')
            ->get();

        $checkpoints = Checkpoint::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereIn('id', $rows->pluck('checkpoint_id')->filter()->unique()->values())
            ->get()
            ->keyBy('id');

        $devices = EntranceDevice::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereIn('id', $rows->pluck('device_id')->merge($rows->pluck('cancelled_by_device_id'))->filter()->unique()->values())
            ->get()
            ->keyBy('id');

        $people = Person::query()
            ->whereIn('id', $rows->pluck('actor_user_id')
                ->push($admission->holder_user_id, $admission->buyer_user_id)
                ->filter()
                ->unique()
                ->values())
            ->get()
            ->keyBy('id');

        $summary = $admission->registration_id === null ? null : RegistrationSummary::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('registration_id', $admission->registration_id)
            ->first();

        $event = EventSummary::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $admission->event_id)
            ->first();

        $day = LatestAcceptedCheckIn::day($brandId, $admission->event_id, $now);
        $direction = LatestAcceptedCheckIn::direction($brandId, $admission->id, $day->dayId);
        // The list's own rule (`AttendeeRowData::actions()`), so the page and
        // the list cannot disagree about what the console offers.
        $actions = AttendeeRowData::actions($admission->state, $direction, $day->outsideEveryDay, OwedChecks::for($admission, $day->dayId));

        $holder = $admission->holder_user_id === null ? null : $people->get($admission->holder_user_id);
        $buyer = $admission->buyer_user_id === null ? null : $people->get($admission->buyer_user_id);
        $registrationId = $admission->registration_id;

        return new TicketDetailData(
            admissionId: $admission->id,
            reference: TicketReference::of($admission->id),
            state: $admission->state->value,
            role: $admission->role,
            validFrom: $admission->valid_from?->toIso8601String(),
            validUntil: $admission->valid_until?->toIso8601String(),
            eventId: $admission->event_id,
            eventName: $event->name ?? $admission->event_id,
            holderUserId: $admission->holder_user_id,
            holderName: $holder?->display_name,
            holderUsername: $holder?->username,
            buyerUserId: $admission->buyer_user_id,
            buyerName: $buyer?->display_name,
            buyerUsername: $buyer?->username,
            ticketType: $summary->type_name ?? $admission->role,
            registrationId: $registrationId,
            registrationShortId: $registrationId === null ? null : strtoupper(substr($registrationId, -8)),
            registrationTypeName: $summary?->type_name,
            registrationStatus: $summary?->status,
            doorChecks: $this->doorChecks($admission, $rows),
            history: array_values($rows->map(fn (CheckIn $row): CheckInHistoryRowData => $this->historyRow($row, $checkpoints, $devices, $people))->all()),
            badgeUrl: $canPrintBadge && app(A6BadgeSource::class)->mediaIdFor($admission) !== null
                ? route('admin.admissions.a6', ['admission' => $admission->id], absolute: false)
                : null,
            canPrintBadge: $canPrintBadge,
            labelAllowed: app(BadgePolicy::class)->labelFor($admission),
            a6Allowed: app(BadgePolicy::class)->a6For($admission)['enabled'],
            canCheckIn: $actions['canCheckIn'],
            canCheckOut: $actions['canCheckOut'],
            owedDoorChecks: $actions['owedDoorChecks'],
            locks: AdmissionLocks::dataFor($brandId, [$admission->id])[$admission->id] ?? [],
            issuances: array_values(BadgeIssuance::withoutBrandScope()
                ->where('brand_id', $brandId)
                ->where('admission_id', $admission->id)
                ->orderBy('issued_at')
                ->orderBy('id')
                ->get()
                ->map(fn (BadgeIssuance $issuance): BadgeIssuanceRowData => new BadgeIssuanceRowData(
                    $issuance->id,
                    $issuance->medium,
                    $issuance->route,
                    $issuance->reprint,
                    $issuance->issued_at->toIso8601String(),
                ))
                ->all()),
            labelStations: $labelStations,
            serial: $admission->serial,
        );
    }

    /**
     * Every stamped condition with the latest outcome an accepted row
     * recorded for it, on any day: the rows are oldest first, so a later
     * answer overwrites an earlier one.
     *
     * @param  Collection<int, CheckIn>  $rows
     * @return list<TicketDoorCheckData>
     */
    private function doorChecks(Admission $admission, Collection $rows): array
    {
        $latest = [];

        foreach ($rows as $row) {
            if ($row->result !== CheckInResult::Accepted || $row->isCancelled()) {
                continue;
            }

            foreach ($row->conditions_checked ?? [] as $answer) {
                // Only ticket-type answers speak for a ticket condition; an
                // event-wide answer with the same key is another check.
                if (($answer['source'] ?? 'type') === 'type' && in_array($answer['outcome'], OwedDoorChecks::OUTCOMES, true)) {
                    $latest[$answer['key']] = $answer['outcome'];
                }
            }
        }

        return array_map(
            static fn (array $condition): TicketDoorCheckData => new TicketDoorCheckData(
                key: $condition['key'],
                label: $condition['label'],
                verification: $condition['verification'],
                documentHint: $condition['document_hint'],
                outcome: $latest[$condition['key']] ?? null,
            ),
            $admission->entry_conditions ?? [],
        );
    }

    /**
     * @param  Collection<string, Checkpoint>  $checkpoints
     * @param  Collection<string, EntranceDevice>  $devices
     * @param  Collection<string, Person>  $people
     */
    private function historyRow(CheckIn $row, Collection $checkpoints, Collection $devices, Collection $people): CheckInHistoryRowData
    {
        $checkpoint = $row->checkpoint_id === null ? null : $checkpoints->get($row->checkpoint_id);
        $device = $row->device_id === null ? null : $devices->get($row->device_id);
        $cancelledBy = $row->cancelled_by_device_id === null ? null : $devices->get($row->cancelled_by_device_id);
        $actor = $row->actor_user_id === null ? null : $people->get($row->actor_user_id);
        $rejected = $row->result === CheckInResult::Rejected;
        $direction = $row->direction === 'out' ? 'out' : 'in';

        return new CheckInHistoryRowData(
            id: $row->id,
            scannedAt: $row->scanned_at->toIso8601String(),
            direction: $direction,
            result: $row->result->value,
            reason: $rejected
                ? (CheckInRejectionReason::tryFrom((string) $row->reason_code)?->consoleSentence($direction) ?? $row->reason_code)
                : null,
            source: $checkpoint?->kind === CheckpointKind::Console ? 'console' : 'door',
            checkpointName: $checkpoint?->name,
            deviceLabel: $device?->label,
            actorUserId: $row->actor_user_id,
            actorName: $actor?->display_name,
            actorUsername: $actor?->username,
            cancelledAt: $row->cancelled_at?->toIso8601String(),
            cancelledByDeviceLabel: $cancelledBy?->label,
        );
    }
}
