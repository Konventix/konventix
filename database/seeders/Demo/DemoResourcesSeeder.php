<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Konventix\Admission\Actions\AssignHolder;
use Konventix\Admission\Models\Admission;
use Konventix\Event\Models\Event;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Models\Registration;
use Konventix\Resources\Actions\AssignPlaceToAdmission;
use Konventix\Resources\Actions\ConfirmResourceBooking;
use Konventix\Resources\Actions\CreatePlan;
use Konventix\Resources\Actions\CreateSeatClaims;
use Konventix\Resources\Actions\HoldResourceBooking;
use Konventix\Resources\Actions\PublishPlan;
use Konventix\Resources\Actions\SavePlan;
use Konventix\Resources\Data\PlanData;
use Konventix\Resources\Data\PlanDocumentData;
use Konventix\Resources\Data\PlanSaveData;
use Konventix\Resources\Enums\CapacityMode;
use Konventix\Resources\Enums\PlanVersionSource;
use Konventix\Resources\Enums\SeatingMode;
use Konventix\Resources\Enums\StationType;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\Resource;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Models\ResourceType;
use Konventix\Resources\Models\SeatRow;
use Konventix\Resources\Models\Station;

/**
 * The bookable inventory the archetype declares: a LAN's seat grid, a fair's
 * booth rows and meeting rooms, and a quantity-mode locker bank in both —
 * every catalogue carries each capacity mode (ADR-0034), because the two are
 * enforced by different mechanisms and a demo that only shows `unit` hides
 * half the module.
 *
 * The catalogue is seeded *before* registrations on purpose. A confirmed
 * registration whose type grants a `resource_claim` books its resource
 * through `FulfilResourceClaims`, and that fails soft when the type does not
 * exist yet — the exhibitor would register fine and silently get no booth.
 *
 * Bookings that do not come from a claim (the seats) are placed through the
 * real hold/confirm pair rather than the factory, so the demo carries the
 * interval-overlap guard's actual output.
 *
 * Idempotent per type slug and per holder.
 */
final class DemoResourcesSeeder
{
    public function __construct(
        private readonly HoldResourceBooking $hold,
        private readonly ConfirmResourceBooking $confirm,
        private readonly ActionDispatcher $dispatcher,
        private readonly CreateSeatClaims $createSeatClaims,
        private readonly AssignHolder $assignHolder,
    ) {}

    /**
     * Every type the archetype declares, keyed by name — the claimed type (a
     * booth in both archetypes, which the trade registration type grants a
     * claim on) and the floor-plan type (seats at a LAN, meeting rooms at a
     * fair) both come out of this map by name (`claimedResourceTypeName()`,
     * `floorPlanResourceTypeName()`) rather than two separate return values.
     *
     * @return array<string, ResourceType>
     */
    public function seedCatalogue(Event $event, EventArchetype $archetype): array
    {
        $types = [];

        foreach ($archetype->resourceCatalogue() as $definition) {
            $type = $this->resourceType(
                $event,
                $definition['name'],
                $definition['mode'],
                holdMinutes: $definition['holdMinutes'],
            );

            $this->seedUnits(
                $type,
                $definition['count'],
                $this->labeller($definition['name'], $definition['labels']),
                capacity: $definition['capacity'],
            );

            $types[$definition['name']] = $type;
        }

        return $types;
    }

    /**
     * One hall plan per event (design §4.4), through the real `CreatePlan`
     * Action rather than a factory row — an empty `konventix.plan/v1`
     * document, no places yet. The operator console's plan screens
     * (`admin.plans.edit`/`.download`/`.occupancy`) otherwise have nothing
     * seeded to open: a genuine seed gap the sweep in `DryRunTest` caught,
     * since a console screen nobody can reach is worth knowing about. This
     * plan is deliberately disconnected from the catalogue above — the seat
     * and booth inventory is still seeded straight into `resources` (see the
     * class docblock) — so it stays a minimal, honest "awaiting layout" plan
     * rather than one pretending to describe the floor the seats live on.
     */
    public function seedPlan(Event $event): Plan
    {
        $existing = Plan::query()->where('event_id', $event->getKey())->first();

        if ($existing !== null) {
            return $existing;
        }

        return $this->dispatcher->as(Actor::system('resources:demo-seeder'))->dispatch(
            CreatePlan::class,
            $event->brand_id,
            new PlanData(
                eventId: $event->getKey(),
                name: 'Floor plan',
                floorLabel: null,
                widthMm: 20000,
                heightMm: 15000,
            ),
            null,
        );
    }

    /**
     * F5b (D-COM-25, ADR-0086, ADR-0087): one station of type `pickup` on the
     * event's plan, and the plan published, so the LAN's drinks pre-order has
     * the one pickup point it needs — drawn and published through the real
     * Actions, so Commerce learns it from `StationChanged` like any other.
     * The plan has no places, so publishing it offers no seat. Idempotent on
     * the plan already carrying a station.
     */
    public function seedPickupPoint(Plan $plan): void
    {
        if (Station::withoutBrandScope()->withTrashed()->where('plan_id', $plan->id)->exists()) {
            return;
        }

        $system = $this->dispatcher->as(Actor::system('resources:demo-seeder'));
        $document = $plan->document->toArray();
        $document['elements'][] = [
            'id' => (string) Str::ulid(),
            'kind' => 'station',
            'parentId' => null,
            'label' => 'Infopoint',
            'layer' => 'default',
            'x' => 2000,
            'y' => 1500,
            'rotation' => 180,
            'shape' => ['type' => 'point'],
            'stationType' => StationType::Pickup->value,
            'active' => true,
        ];

        $system->dispatch(
            SavePlan::class,
            $plan,
            new PlanSaveData(expectedVersion: $plan->version, document: PlanDocumentData::from($document), resolutions: []),
            null,
            PlanVersionSource::Editor,
        );

        $system->dispatch(PublishPlan::class, $plan->fresh());
    }

    /**
     * Row tickets (#612, ADR-0090, design §13): one row of eight seats,
     * "Reihe 1", groups only, drawn on the LAN's published plan through the
     * real `SavePlan` — the row the demo row ticket ("Clan row") takes at its
     * checkout, so the editor's row outline, the seat assignment and the
     * public plan all have a booked row to show. The places are the
     * floor-plan category's (`Seat`), the same category the row ticket's
     * grant names. Idempotent on the plan already carrying a row.
     */
    public function seedClanRow(Plan $plan, ResourceType $seatType): void
    {
        if (SeatRow::withoutBrandScope()->withTrashed()->where('plan_id', $plan->id)->exists()) {
            return;
        }

        $plan = $plan->fresh() ?? $plan;
        $rowId = (string) Str::ulid();
        $document = $plan->document->toArray();

        for ($seat = 1; $seat <= 8; $seat++) {
            $ref = sprintf('R1-%02d', $seat);
            $document['elements'][] = [
                'id' => (string) Str::ulid(),
                'kind' => 'place',
                'parentId' => null,
                'ref' => $ref,
                'label' => $ref,
                'layer' => 'default',
                'x' => 3000 + ($seat - 1) * 1000,
                'y' => 6000,
                'rotation' => 0,
                'shape' => ['type' => 'rect', 'w' => 800, 'h' => 800, 'radius' => null, 'rx' => null, 'ry' => null, 'points' => null],
                'resourceTypeId' => $seatType->getKey(),
                'accessible' => false,
                'detached' => false,
                'blocked' => false,
                'seatRowId' => $rowId,
            ];
        }

        $document['seatRows'][] = ['id' => $rowId, 'label' => 'Reihe 1', 'groupsOnly' => true];

        $this->dispatcher->as(Actor::system('resources:demo-seeder'))->dispatch(
            SavePlan::class,
            $plan,
            new PlanSaveData(expectedVersion: $plan->version, document: PlanDocumentData::from($document), resolutions: []),
            null,
            PlanVersionSource::Editor,
        );
    }

    /**
     * The seat card (D-RES-16, ADR-0093) has somebody to name: the clan's buyer
     * takes the first ticket of the row ticket, agrees to be shown on the seating
     * plan and picks the row's first seat — through the real Actions, as they
     * would on the ticket page and in the profile settings, so `/pages/seating`
     * shows "Blocked by row ticket", the row, "Demo Clan" and one handle with a
     * profile link where the viewer may open it. A buyer who already holds a
     * ticket of the row ticket keeps it; a clan with a seat picked is left
     * alone, so a re-run changes nothing. Runs after the competition slice,
     * which decides who may enter on the tickets people hold.
     */
    public function seedNamedClanSeat(Event $event): void
    {
        $claim = ResourceClaim::withoutBrandScope()
            ->where('brand_id', $event->brand_id)
            ->where('event_id', $event->getKey())
            ->whereNotNull('row_seats_min')
            ->whereNotNull('seat_row_id')
            ->where('group_name', 'Demo Clan')
            ->first();

        $captain = $claim === null ? null : User::query()->find($claim->registrant_user_id);

        if ($claim === null || $captain === null || $captain->username === null) {
            return;
        }

        $alreadyPicked = ResourceBooking::withoutBrandScope()
            ->where('claim_id', $claim->getKey())
            ->whereNotNull('admission_id')
            ->exists();

        $place = Resource::withoutBrandScope()
            ->where('seat_row_id', $claim->seat_row_id)
            ->orderBy('seat_row_position')
            ->first();

        if ($alreadyPicked || $place === null) {
            return;
        }

        $tickets = ResourceAdmission::withoutBrandScope()
            ->where('registration_id', $claim->registration_id)
            ->orderBy('id')
            ->get();
        $ticket = $tickets->firstWhere('holder_user_id', $captain->getKey())
            ?? $tickets->first(fn (ResourceAdmission $candidate): bool => $candidate->holder_user_id === null);

        if ($ticket === null) {
            return;
        }

        if ($ticket->holder_user_id === null) {
            $admission = Admission::withoutBrandScope()->whereKey($ticket->getKey())->first();

            if ($admission === null) {
                return;
            }

            $this->assignHolder->handle($admission, (string) $captain->getKey(), AssignHolder::ACTOR_MANAGER, (string) $captain->getKey());
            $ticket = $ticket->fresh() ?? $ticket;
        }

        // The person's own consent (ADR-0089), told to Resources the way
        // Identity tells it.
        $captain->forceFill(['show_seat_publicly' => true])->save();
        event(new UserProfileUpdated(
            userId: (string) $captain->getKey(),
            email: $captain->email,
            displayName: $captain->name,
            username: $captain->username,
            tagline: $captain->tagline,
            statusEmoji: $captain->status_emoji,
            socialLinks: $captain->social_links ?? [],
            visibility: $captain->profile_visibility->value,
            listedInAttendees: $captain->listed_in_attendees,
            locale: $captain->locale,
            updatedAt: now()->toIso8601String(),
            showSeatPublicly: true,
        ));

        $this->dispatcher->as(Actor::system('resources:demo-seeder'))->dispatch(
            AssignPlaceToAdmission::class,
            $claim,
            $ticket,
            (string) $place->getKey(),
            AssignPlaceToAdmission::ACTOR_REGISTRANT,
            (string) $captain->getKey(),
        );
    }

    /**
     * How a type's units are named. A seat grid reads as rows and numbers, a
     * booth row as a running count, and a quantity-mode row is a single
     * bank whose capacity is the interesting number.
     *
     * @return callable(int): string
     */
    private function labeller(string $name, string $style): callable
    {
        return match ($style) {
            'grid' => fn (int $index): string => sprintf(
                '%s-%02d',
                $this->rowLetter(intdiv($index - 1, 8)),
                (($index - 1) % 8) + 1,
            ),
            'bank' => fn (): string => $name.' bank',
            default => fn (int $index): string => $name.' '.$index,
        };
    }

    /**
     * The row letter for a seat grid line. Wraps at `Z` rather than walking
     * off the end of the alphabet into control characters, so the label stays
     * a label whatever the catalogue's seat count is.
     */
    private function rowLetter(int $row): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';

        return $alphabet[$row % strlen($alphabet)];
    }

    /**
     * A handful of bookings on the archetype's floor plan — seats at a LAN,
     * meeting rooms at a fair — held by real registrations, so the plan is
     * not uniformly free. Confirmed and held are both represented: a held
     * booking is what the hold-expiry sweep exists for.
     *
     * @param  Collection<int, string>  $registrationIds
     */
    public function seedFloorPlanBookings(Event $event, Collection $registrationIds, EventArchetype $archetype): void
    {
        $window = ResourceEventWindow::forEvent($event->brand_id, $event->getKey());

        if ($window === null || $registrationIds->isEmpty()) {
            return;
        }

        $type = ResourceType::query()->firstWhere(
            'slug',
            $this->slug($event, $archetype->floorPlanResourceTypeName()),
        );

        if ($type === null) {
            return;
        }

        $free = Resource::query()
            ->where('resource_type_id', $type->getKey())
            ->orderBy('label')
            ->get()
            ->reject(fn (Resource $resource): bool => ResourceBooking::query()
                ->where('resource_id', $resource->getKey())
                ->exists())
            ->values();

        $holders = $registrationIds->values();

        $free->take($holders->count())->each(
            function (Resource $bookable, int $index) use ($holders, $window): void {
                $registrationId = (string) $holders->get($index);

                $booking = $this->hold->handle(
                    resource: $bookable,
                    holderType: ResourceBooking::HOLDER_REGISTRATION,
                    holderId: $registrationId,
                    startsAt: $window->starts_at,
                    endsAt: $window->ends_at,
                    registrationId: $registrationId,
                );

                // Every third booking is left on hold, so the plan shows
                // both states and the expiry sweep has something to find.
                if ($index % 3 !== 2) {
                    $this->confirm->handle($booking);
                }
            },
        );
    }

    private function resourceType(Event $event, string $name, CapacityMode $mode, int $holdMinutes): ResourceType
    {
        $slug = $this->slug($event, $name);

        $existing = ResourceType::query()->firstWhere('slug', $slug);

        if ($existing !== null) {
            return $existing;
        }

        return ResourceType::factory()
            ->forEvent($event->getKey())
            ->create([
                'name' => $name,
                'slug' => $slug,
                'mode' => $mode,
                'hold_minutes' => $holdMinutes,
            ]);
    }

    /**
     * @param  callable(int): string  $label
     */
    private function seedUnits(ResourceType $type, int $count, callable $label, int $capacity = 1): void
    {
        $existing = Resource::query()->where('resource_type_id', $type->getKey())->count();

        for ($index = $existing + 1; $index <= $count; $index++) {
            Resource::factory()->ofType($type)->create([
                'label' => $label($index),
                'capacity' => $capacity,
            ]);
        }
    }

    private function slug(Event $event, string $name): string
    {
        return Str::slug($event->slug.'-'.$name);
    }

    /**
     * A genuine, unplaced seat claim for every confirmed registration of the
     * event, against the floor-plan resource type (seats at a LAN, meeting
     * rooms at a fair) — through the real `CreateSeatClaims` Action, the same
     * one `FulfilClaimsOnRegistrationConfirmed` calls for a real `seating`
     * grant. None of the seeded registration types carries that grant
     * (#282 tracks giving one its own), so without this a registrant's own
     * seat-picker screen 404s on "no claim" — the ownership rule working
     * exactly as designed, on data that never gave anyone anything to own.
     *
     * Every confirmed registration gets one, not just one type's, because
     * which registrant `DemoComplianceSeeder`'s account-screen walk logs in
     * as is picked by registration-independent criteria (it prefers payers,
     * GitLab #185) — a claim on only one type would leave the picker
     * reachable by luck of the draw rather than by design. Queried fresh
     * rather than handed a registration list: Commerce's own priced type
     * confirms registrants after this event's plain catalogue does (see
     * `SeedDemoDataCommand::seedEvent()`), so a snapshot taken earlier would
     * miss them.
     *
     * Claims never touch booking inventory — `CreateSeatClaims` only records
     * the entitlement, and a booking happens only once something is picked —
     * so this cannot conflict with the direct holds `seedFloorPlanBookings`
     * already places on the same resource type.
     */
    public function seedSeatClaims(Event $event, EventArchetype $archetype): void
    {
        $type = ResourceType::query()->firstWhere(
            'slug',
            $this->slug($event, $archetype->floorPlanResourceTypeName()),
        );

        if ($type === null) {
            return;
        }

        Registration::query()
            ->where('event_id', $event->getKey())
            ->where('status', RegistrationStatus::Confirmed)
            ->whereNotNull('registrant_user_id')
            ->get(['id', 'registrant_user_id'])
            ->each(function (Registration $registration) use ($event, $type): void {
                $this->createSeatClaims->handle(
                    registrationId: (string) $registration->getKey(),
                    eventId: $event->getKey(),
                    brandId: $event->brand_id,
                    registrantUserId: $registration->registrant_user_id,
                    grants: [[
                        'kind' => 'seating',
                        'role' => 'seat',
                        'quantity' => 1,
                        'resource_type_id' => null,
                        'resource_type_ids' => [$type->getKey()],
                        'seating_mode' => SeatingMode::Pick->value,
                    ]],
                );
            });
    }
}
