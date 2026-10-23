<?php

declare(strict_types=1);

namespace Konventix\Resources\Gdpr;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\GdprHandler;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\PlanVersion;
use Konventix\Resources\Models\PlanViewPreset;
use Konventix\Resources\Models\Resource as BookableResource;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceCompetitionEntrant;
use Konventix\Resources\Models\ResourceRowReminder;
use Konventix\Resources\Models\SeatPerson;
use Konventix\Resources\Support\PublicSeatNames;

/**
 * Resources' contribution to GDPR export and deletion (design §9.5).
 *
 * Four places point at a person: `resource_claims.registrant_user_id`
 * (who may pick for a registration; the row ticket's `group_name` is theirs too
 * — exported, and cleared on deletion), `resource_plans.created_by` and
 * `resource_plan_versions.created_by` (who drew the plan),
 * `resource_plan_views.created_by` (who saved a named view of a plan, F3b),
 * and
 * `resource_bookings.holder_id` where `holder_type` is `operator` (an
 * orga reservation made by that user). The read models of other modules'
 * rows name people too: `resource_admissions` (holder, buyer) and, since
 * F3d, `resource_competition_entrants.member_user_ids` (the rosters the seat
 * overlay reads), which loses the person and keeps the entry. Everything
 * else references a registration, which Registration tombstones itself.
 * The seat plan's name (ADR-0089) is Resources' own copy of the handle and
 * the opt-in (`resource_seat_people`): exported as what it says, and on
 * deletion tombstoned *first* — the person's claims and tickets are how their
 * events are found, and the cached public answers that carry their handle are
 * dropped with them, so the name is gone at once and not at the next TTL.
 *
 * The row-seat reminders (#614, D-RES-13) keep one receipt per claim, person
 * and stage (`resource_row_reminders`); it names the person it was sent to, so
 * it is exported with them and deleted on erasure.
 *
 * Export is what those rows say about the person: the claims, the seat
 * bookings they fulfil (plan name, ref, label, state, interval), their
 * operator reservations, the plans they created, the versions they
 * authored and the named views they saved (name and plan) — never the plan
 * document itself, which is the operator's work,
 * not the subject's. A plan's `created_by` and its versions' `created_by`
 * are exported separately: `CreatePlan` writes no version row (design
 * §4.4), so a plan whose creator never went on to save it has nothing in
 * `plan_versions` to surface it.
 *
 * Deletion nulls the pointers and keeps the rows in both modes: a booking
 * is the event's occupancy history and a plan version its editing history.
 * The subject is a person, not a person-at-a-brand (ADR-0050 §2): every
 * query drops the brand scope. An email-only subject cannot be answered —
 * nothing here keys on an address. Both methods are idempotent.
 *
 * An operator reservation carries no clock and may stay confirmed
 * indefinitely, so its `holder_id` can be nulled here long before anyone
 * releases it — `ResourceBookingReleased`/`Confirmed` read that column back
 * and must tolerate null (2026-09-10 follow-up: this was a reachable
 * TypeError on the plan console's unreserve button before those events'
 * `$holderId` was widened; see `ResourcesGdprHandlerTest.php`, "releases an
 * operator reservation whose holder was already erased, without
 * crashing"). Only that `operator` case ever nulls:
 * `resource_bookings_registration_holder_not_null` forbids it for
 * `holder_type = 'registration'` at the schema level.
 */
final class ResourcesGdprHandler implements GdprHandler
{
    public function module(): string
    {
        return 'resources';
    }

    public function exportFor(SubjectRef $subject): array
    {
        if (! $subject->isAccountBacked()) {
            return [];
        }

        $subjectId = (string) $subject->userId;

        $claims = ResourceClaim::withoutBrandScope()
            ->where('registrant_user_id', $subjectId)
            ->orderBy('created_at')
            ->get();

        $bookings = ResourceBooking::withoutBrandScope()
            ->where(function (Builder $query) use ($subjectId, $claims): void {
                $query->whereIn('claim_id', $claims->modelKeys())
                    ->orWhere(fn (Builder $reservations): Builder => $reservations
                        ->where('holder_type', ResourceBooking::HOLDER_OPERATOR)
                        ->where('holder_id', $subjectId));
            })
            ->orderBy('created_at')
            ->get();

        $places = $this->placesOf($bookings);

        $plansCreated = Plan::withoutBrandScope()
            ->where('created_by', $subjectId)
            ->orderBy('created_at')
            ->get();

        $versions = PlanVersion::withoutBrandScope()
            ->where('created_by', $subjectId)
            ->orderBy('created_at')
            ->get();

        $views = PlanViewPreset::withoutBrandScope()
            ->where('created_by', $subjectId)
            ->orderBy('created_at')
            ->get();

        $planNames = $this->planNames(array_map('strval', [
            ...$places->pluck('plan_id')->filter()->values()->all(),
            ...$plansCreated->pluck('id')->values()->all(),
            ...$versions->pluck('plan_id')->values()->all(),
            ...$views->pluck('plan_id')->values()->all(),
        ]));

        return [
            'claims' => $claims
                ->map(fn (ResourceClaim $claim): array => [
                    'id' => $claim->id,
                    'event_id' => $claim->event_id,
                    'registration_id' => $claim->registration_id,
                    'seating_mode' => $claim->seating_mode->value,
                    'quantity' => $claim->quantity,
                    'state' => $claim->state->value,
                    // The group name of a row ticket's row (ADR-0090): text the
                    // subject typed, public on the seat plan under the event's switch.
                    'group_name' => $claim->group_name,
                    'created_at' => $claim->created_at?->toIso8601String(),
                ])
                ->all(),
            'bookings' => $bookings
                ->map(function (ResourceBooking $booking) use ($places, $planNames): array {
                    $place = $places->get($booking->resource_id);

                    return [
                        'id' => $booking->id,
                        'holder_type' => $booking->holder_type,
                        'registration_id' => $booking->registration_id,
                        'plan' => $place !== null ? ($planNames[$place->plan_id] ?? null) : null,
                        'ref' => $place?->ref,
                        'label' => $booking->label ?? $place?->label,
                        'state' => $booking->state->value,
                        'starts_at' => $booking->starts_at->toIso8601String(),
                        'ends_at' => $booking->ends_at->toIso8601String(),
                        'created_at' => $booking->created_at?->toIso8601String(),
                    ];
                })
                ->all(),
            'plans' => $plansCreated
                ->map(fn (Plan $plan): array => [
                    'id' => $plan->id,
                    'event_id' => $plan->event_id,
                    'name' => $plan->name,
                    'created_at' => $plan->created_at?->toIso8601String(),
                ])
                ->all(),
            'plan_versions' => $versions
                ->map(fn (PlanVersion $version): array => [
                    'plan_id' => $version->plan_id,
                    'plan' => $planNames[$version->plan_id] ?? null,
                    'version' => $version->version,
                    'source' => $version->source->value,
                    'created_at' => $version->created_at?->toIso8601String(),
                ])
                ->all(),
            'plan_views' => $views
                ->map(fn (PlanViewPreset $view): array => [
                    'id' => $view->id,
                    'plan_id' => $view->plan_id,
                    'plan' => $planNames[$view->plan_id] ?? null,
                    'name' => $view->name,
                    'created_at' => $view->created_at?->toIso8601String(),
                ])
                ->all(),
            // The admission read model (#292 §10): the tickets this person
            // holds or bought, as far as seating knows them — ids and
            // state, nothing about the other people on the booking.
            'admissions' => ResourceAdmission::withoutBrandScope()
                ->where(fn (Builder $query): Builder => $query
                    ->where('holder_user_id', $subjectId)
                    ->orWhere('buyer_user_id', $subjectId))
                ->orderBy('created_at')
                ->get()
                ->map(fn (ResourceAdmission $admission): array => [
                    'id' => $admission->id,
                    'event_id' => $admission->event_id,
                    'registration_id' => $admission->registration_id,
                    'holds' => $admission->holder_user_id === $subjectId,
                    'bought' => $admission->buyer_user_id === $subjectId,
                    'state' => $admission->state,
                ])
                ->all(),
            // The row-seat reminders they were sent (#614, D-RES-13): which
            // claim, which stage, when — the receipts the sweep keeps so a
            // reminder is sent once. Nothing of anybody else.
            'row_reminders' => ResourceRowReminder::withoutBrandScope()
                ->where('user_id', $subjectId)
                ->orderBy('sent_at')
                ->orderBy('stage')
                ->get()
                ->map(fn (ResourceRowReminder $receipt): array => [
                    'claim_id' => $receipt->claim_id,
                    'stage' => $receipt->stage,
                    'sent_at' => $receipt->sent_at->toIso8601String(),
                ])
                ->all(),
            // What the public seat plan may print of this person (ADR-0089):
            // their own handle and their own choice, nothing of anybody else.
            'public_seat_name' => SeatPerson::query()
                ->whereKey($subjectId)
                ->whereNull('anonymized_at')
                ->get()
                ->map(fn (SeatPerson $person): array => [
                    'username' => $person->username,
                    'shown_on_public_seat_plans' => $person->shows_seat_publicly,
                    'updated_at' => $person->updated_at?->toIso8601String(),
                ])
                ->values()
                ->all(),
            // The competition read model (F3d): the entries this person is on
            // the roster of, as the seat overlay knows them — never the other
            // people on the roster.
            'competition_entries' => $this->competitionEntriesOf($subjectId)
                ->map(fn (ResourceCompetitionEntrant $entrant): array => [
                    'id' => $entrant->id,
                    'event_id' => $entrant->event_id,
                    'competition_id' => $entrant->competition_id,
                    'team' => $entrant->team_name,
                    'state' => $entrant->state,
                ])
                ->values()
                ->all(),
        ];
    }

    public function delete(SubjectRef $subject, DeletionMode $mode): void
    {
        if (! $subject->isAccountBacked()) {
            return;
        }

        $subjectId = (string) $subject->userId;

        // First: it finds the person's events through the rows nulled below.
        app(PublicSeatNames::class)->forget($subjectId);

        // The group name goes with the person (ADR-0090, D-RES-14): a clan name
        // the subject typed is theirs, and `forget()` above has already queued the
        // drop of the cached public answers that may print it.
        ResourceClaim::withoutBrandScope()
            ->where('registrant_user_id', $subjectId)
            ->update(['registrant_user_id' => null, 'group_name' => null]);

        Plan::withoutBrandScope()
            ->where('created_by', $subjectId)
            ->update(['created_by' => null]);

        PlanVersion::withoutBrandScope()
            ->where('created_by', $subjectId)
            ->update(['created_by' => null]);

        PlanViewPreset::withoutBrandScope()
            ->where('created_by', $subjectId)
            ->update(['created_by' => null]);

        ResourceBooking::withoutBrandScope()
            ->where('holder_type', ResourceBooking::HOLDER_OPERATOR)
            ->where('holder_id', $subjectId)
            ->update(['holder_id' => null]);

        // The read model follows Admission's own tombstone (#292 §10): the
        // row stays — the seat is the ticket's — the person leaves it.
        ResourceAdmission::withoutBrandScope()
            ->where('holder_user_id', $subjectId)
            ->update(['holder_user_id' => null]);
        ResourceAdmission::withoutBrandScope()
            ->where('buyer_user_id', $subjectId)
            ->update(['buyer_user_id' => null]);

        // The reminder receipts name the person and nothing else is kept in
        // them (#614): they go with the subject.
        ResourceRowReminder::withoutBrandScope()
            ->where('user_id', $subjectId)
            ->delete();

        // The seat overlay's rosters (F3d): the entry stays — the team plays
        // on — the person leaves its member list.
        foreach ($this->competitionEntriesOf($subjectId) as $entrant) {
            $entrant->forceFill([
                'member_user_ids' => array_values(array_filter(
                    $entrant->member_user_ids,
                    static fn (string $userId): bool => $userId !== $subjectId,
                )),
            ])->save();
        }
    }

    /**
     * The competition entries whose roster names the person, oldest first.
     *
     * @return Collection<int, ResourceCompetitionEntrant>
     */
    private function competitionEntriesOf(string $subjectId): Collection
    {
        return ResourceCompetitionEntrant::withoutBrandScope()
            ->whereJsonContains('member_user_ids', $subjectId)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * The places behind the bookings, keyed by resource id. Soft-deleted
     * places are included: a booking on a place the operator later removed
     * from the plan is still part of the person's history.
     *
     * @param  Collection<int, ResourceBooking>  $bookings
     * @return Collection<string, BookableResource>
     */
    private function placesOf(Collection $bookings): Collection
    {
        return BookableResource::withoutBrandScope()
            ->withTrashed()
            ->whereIn('id', $bookings->pluck('resource_id')->unique()->all())
            ->get(['id', 'plan_id', 'ref', 'label'])
            ->keyBy('id');
    }

    /**
     * @param  list<string>  $planIds
     * @return array<string, string>
     */
    private function planNames(array $planIds): array
    {
        if ($planIds === []) {
            return [];
        }

        return Plan::withoutBrandScope()
            ->whereIn('id', array_values(array_unique($planIds)))
            ->pluck('name', 'id')
            ->all();
    }
}
