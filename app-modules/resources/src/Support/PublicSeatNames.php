<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Users\OpenableProfiles;
use Konventix\Resources\Data\PublicSeatNameData;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Models\SeatPerson;

/**
 * Who a public seat plan may name (ADR-0089), and the one place a name
 * leaves this module.
 *
 * A place carries a name only when **both** consents are in: the event's
 * switch (`resource_event_windows.seat_names_public`, Event's
 * `seat_names_public`) and the occupant's own (`resource_seat_people`, the
 * account's `show_seat_publicly`). The occupant is the person the organizer's
 * own plan names (`PlanConsoleReader::occupancy()`): the ticket's holder, else
 * the claim's registrant — so the name, the team and the status on a seat
 * always speak of one person, and a ticket handed to a friend names the
 * friend. An orga reservation has neither and is never named, and neither is
 * a provisional hold: a place is named once its booking is confirmed.
 * **A row ticket's place is named only when it is picked** (ADR-0090): a
 * booking the claim holds without a ticket is the row's, not the buyer's, so an
 * unpicked seat names nobody and a seat bound to a ticket nobody holds does too.
 *
 * What is printed is the handle (ADR-0065): `SeatPerson::username`, nothing
 * else of the person is read here. A person with no handle has no entry —
 * never a placeholder — and so has one erased. The profile link is the
 * guest's (`OpenableProfiles` asked for no viewer, Community active for the
 * brand), because the answer is cached once for everybody.
 *
 * {@see forgetEventsOf()} is the other half: whatever changes who may be named
 * bumps the `seating:{event}` scope of every event the person holds a place
 * in, so the cached occupancy — which holds the names — is rebuilt on the
 * next read.
 */
final class PublicSeatNames
{
    public function __construct(private readonly ModuleGate $gate) {}

    /**
     * ADR-0051 §7's literal path: this module may not import Community's
     * routes, and whether it may be followed is `OpenableProfiles`' answer.
     * Shared with `PublicSeatProfileLinks`, so the two cannot drift.
     */
    public static function profilePath(string $handle): string
    {
        return '/u/'.$handle;
    }

    /**
     * Whether the event lets people who opted in be named (Event's switch, as
     * projected). A window that was never told stays off.
     */
    public function enabledFor(string $brandId, string $eventId): bool
    {
        return (bool) ResourceEventWindow::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->value('seat_names_public');
    }

    /**
     * Whether the event lets its signed-in attendees see every occupied
     * place's handle (#817, ADR-0089, amendment #817; Event's `seat_names_attendees`, as
     * projected). A window that was never told stays off.
     */
    public function enabledForAttendeesOf(string $brandId, string $eventId): bool
    {
        return (bool) ResourceEventWindow::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->value('seat_names_attendees');
    }

    /**
     * The names of the given occupied places, keyed by place id. Three
     * batched reads for the bookings, one for the people and, where a profile
     * link may exist, one round for Community — never one per place.
     *
     * `$everyone` (#817) names each occupant whatever they chose for the
     * public plan: for the attendees' answer only, which the caller gives to
     * a signed-in attendee of the event while its switch is on — never to a
     * public answer.
     *
     * @param  list<string>  $placeIds
     * @return array<string, PublicSeatNameData>
     */
    public function forPlaces(string $brandId, array $placeIds, bool $everyone = false): array
    {
        if ($placeIds === []) {
            return [];
        }

        $bookings = ResourceBooking::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereIn('resource_id', $placeIds)
            // A hold is provisional and lapses: only a firm booking names a person.
            ->where('state', BookingState::Confirmed->value)
            ->get(['resource_id', 'claim_id', 'admission_id']);

        $claims = ResourceClaim::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereIn('id', $bookings->pluck('claim_id')->filter()->unique()->values()->all())
            ->get(['id', 'registrant_user_id', 'row_seats_min'])
            ->keyBy('id');
        $admissions = ResourceAdmission::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereIn('id', $bookings->pluck('admission_id')->filter()->unique()->values()->all())
            ->pluck('holder_user_id', 'id');

        /** @var array<string, string> $occupants place id => user id */
        $occupants = [];

        foreach ($bookings as $booking) {
            $claim = $booking->claim_id === null ? null : $claims->get($booking->claim_id);
            $userId = $booking->admission_id === null ? null : $admissions->get($booking->admission_id);

            // The registrant stands in for a ticket nobody holds — except on a
            // row ticket's claim, whose places are the group's (ADR-0090).
            if ($userId === null && $claim !== null && $claim->row_seats_min === null) {
                $userId = $claim->registrant_user_id;
            }

            if (is_string($userId) && $userId !== '') {
                $occupants[(string) $booking->resource_id] = $userId;
            }
        }

        $people = array_values(array_unique($occupants));
        $handles = $everyone ? SeatPerson::handlesOf($people) : SeatPerson::handlesOfThoseSharing($people);

        if ($handles === []) {
            return [];
        }

        $openable = OpenableProfiles::among(
            array_keys($handles),
            null,
            $this->gate->isActiveForBrand('community', $brandId),
        );

        $names = [];

        foreach ($occupants as $placeId => $userId) {
            if (! isset($handles[$userId])) {
                continue;
            }

            $names[$placeId] = new PublicSeatNameData(
                username: $handles[$userId],
                profileUrl: isset($openable[$userId]) ? self::profilePath($handles[$userId]) : null,
            );
        }

        return $names;
    }

    /**
     * The group names of row tickets (ADR-0090, D-RES-14), by claim id: only
     * a claim whose places are **confirmed** (a hold is provisional, like a
     * handle's place) and that has a name. The one read of
     * `resource_claims.group_name` for a public answer, and the caller makes
     * it only while the event's switch is on — with it off the column is not
     * even read.
     *
     * @param  list<string>  $claimIds
     * @return array<string, string>
     */
    public function groupNamesOf(string $brandId, array $claimIds): array
    {
        if ($claimIds === []) {
            return [];
        }

        $confirmed = ResourceBooking::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereIn('claim_id', $claimIds)
            ->where('state', BookingState::Confirmed->value)
            ->distinct()
            ->pluck('claim_id')
            ->all();

        if ($confirmed === []) {
            return [];
        }

        $names = [];

        foreach (ResourceClaim::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereIn('id', $confirmed)
            ->whereNotNull('group_name')
            ->pluck('group_name', 'id') as $claimId => $name) {
            if (is_string($name) && trim($name) !== '') {
                $names[(string) $claimId] = $name;
            }
        }

        return $names;
    }

    /**
     * Drops the cached public answer of every event the person holds a place
     * in (after the commit): their consent, their handle or their account
     * changed, and the names sit in `seating:{event}`. An event they hold no
     * place in has nothing of theirs cached.
     */
    public function forgetEventsOf(string $userId): void
    {
        /** @var array<string, array{0: string, 1: string}> $events */
        $events = [];

        foreach ([
            ResourceAdmission::withoutBrandScope()->where('holder_user_id', $userId),
            ResourceClaim::withoutBrandScope()->where('registrant_user_id', $userId),
        ] as $rows) {
            foreach ($rows->get(['brand_id', 'event_id']) as $row) {
                $events[$row->brand_id.'|'.$row->event_id] = [$row->brand_id, $row->event_id];
            }
        }

        $cache = app(BrandCache::class);

        foreach ($events as [$brandId, $eventId]) {
            $cache->bumpScopeAfterCommit($brandId, 'seating:'.$eventId);
        }
    }

    /**
     * The person was erased: a tombstone that clears the handle and the
     * consent and that nothing may overwrite (`SeatPerson::isErased()`), and
     * the cached answers of their events dropped — the name goes at once, not
     * at the next TTL. Idempotent: the GDPR handler and `UserAnonymized` both
     * call it, in either order, and a second call changes nothing.
     *
     * Run it before the person's claims and tickets are unlinked: those rows
     * are how their events are found.
     */
    public function forget(string $userId, ?CarbonImmutable $at = null): void
    {
        DB::transaction(function () use ($userId, $at): void {
            $this->forgetEventsOf($userId);

            $row = SeatPerson::query()->find($userId) ?? new SeatPerson(['user_id' => $userId]);
            $row->forceFill([
                'username' => null,
                'shows_seat_publicly' => false,
                'anonymized_at' => $row->anonymized_at ?? $at ?? now(),
            ])->save();
        });
    }
}
