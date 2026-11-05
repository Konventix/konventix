<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Database\Seeders\Demo\Showcase\Floor\Saalplan;
use Database\Seeders\Demo\Showcase\Floor\ShowcaseCrew;
use Database\Seeders\Demo\Showcase\Floor\ShowcaseSeating;
use Database\Seeders\Demo\Showcase\Persona;
use Database\Seeders\Demo\Showcase\ShowcaseBrandSeeder;
use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcasePeopleSeeder;
use Database\Seeders\Demo\Showcase\ShowcasePhase;
use Database\Seeders\Demo\Showcase\ShowcaseSlice;
use Database\Seeders\Demo\Showcase\ShowcaseStage;
use Database\Seeders\Demo\Showcase\Slices\ShowcaseAdmissionSlice;
use Database\Seeders\Demo\Showcase\Slices\ShowcaseCompetitionSlice;
use Database\Seeders\Demo\Showcase\Slices\ShowcaseOperationsSlice;
use Database\Seeders\Demo\Showcase\Slices\ShowcaseProgrammeSlice;
use Database\Seeders\Demo\Showcase\Slices\ShowcaseTicketingSlice;
use Illuminate\Support\Facades\Storage;
use Konventix\Admission\Actions\AssignHolder;
use Konventix\Admission\Models\Admission;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Event\Models\Event;
use Konventix\Event\Models\Venue;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Registration\Actions\SubmitRegistration;
use Konventix\Registration\Data\GrantData;
use Konventix\Registration\Data\SubmitRegistrationData;
use Konventix\Registration\Enums\GrantKind;
use Konventix\Registration\Enums\SeatingMode;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\StationType;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\PlanViewPreset;
use Konventix\Resources\Models\Resource;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceType;
use Konventix\Resources\Models\SeatRow;
use Konventix\Resources\Models\Station;
use Konventix\Resources\Support\ClosedEventSeats;
use Konventix\Staffing\Enums\AssignmentState;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\Shift;
use Konventix\Staffing\Models\ShiftRole;
use Konventix\Staffing\Models\Team;
use Konventix\Staffing\Public\CrewSection;

/*
 * Slice 1 of the showcase (0.36.0 SC-B): the floor and the crew. One seed
 * for the whole file (`seedShowcaseOncePerFileForTest()`). The slices this
 * one depends on are still stubs on this branch, so the seed runs with test
 * stand-ins in their place: a Ticketing stand-in that sells seat, crew and
 * row tickets by the contract's names ("Sitzplatz", "10er Reihe", Ben's
 * row, Anna's and David's seats) and an Admission stand-in that hands the
 * tickets to their holders (Ben + five on his row). The other four slices
 * are no-ops here, so this file pins the Floor slice alone; the complete
 * showcase is the integration pass's. Factories live in the stand-ins only
 * (test code), never in the slice.
 */
beforeEach(function (): void {
    Storage::fake(mediaDiskNameForTest());

    seedShowcaseOncePerFileForTest($this, before: function (): void {
        app()->instance(ShowcaseTicketingSlice::class, floorSliceTicketingStandIn());
        app()->instance(ShowcaseAdmissionSlice::class, floorSliceAdmissionStandIn());

        foreach ([ShowcaseCompetitionSlice::class, ShowcaseProgrammeSlice::class, ShowcaseOperationsSlice::class] as $slice) {
            app()->instance($slice, floorSliceNoOp());
        }
    });

    app(BrandContext::class)->set(showcaseBrandForTest());
});

/**
 * Who buys what per stage: seat tickets (members by number, personas by
 * key), crew tickets placed by the organisers (assign mode), and row
 * tickets in purchase order — on Live another clan buys first, so Ben's
 * checkout gets the next row and the slice moves him to Reihe C1.
 *
 * @return array{seats: list<int|string>, crew: list<int>, rows: list<int|string>}
 */
function floorSliceSales(ShowcaseStage $stage): array
{
    return match ($stage) {
        ShowcaseStage::Archived => ['seats' => range(1, 8), 'crew' => [], 'rows' => []],
        ShowcaseStage::Concluded => ['seats' => range(1, 15), 'crew' => [], 'rows' => []],
        ShowcaseStage::Live => ['seats' => ['anna', 'david', ...range(90, 107)], 'crew' => [140, 141], 'rows' => [145, 'ben']],
        ShowcaseStage::Presale => ['seats' => ['anna', 'david', ...range(110, 127)], 'crew' => [142, 143], 'rows' => ['ben', 144]],
        ShowcaseStage::Cancelled => ['seats' => range(130, 135), 'crew' => [], 'rows' => []],
        default => ['seats' => [], 'crew' => [], 'rows' => []],
    };
}

function floorSliceNoOp(): ShowcaseSlice
{
    return new class implements ShowcaseSlice
    {
        public function setUp(ShowcaseContext $context): void {}

        public function seed(ShowcasePhase $phase, ShowcaseEvent $event, ShowcaseContext $context): void {}

        public function finish(ShowcaseContext $context): void {}
    };
}

function floorSlicePerson(ShowcaseContext $context, int|string $who): User
{
    return is_int($who) ? $context->members()->get($who - 1) : $context->persona(Persona::from($who));
}

/**
 * Types in `Catalogue` on the Floor slice's "Sitzplatz" category, free
 * registrations in `Sales` (confirmed at submission, so Resources makes the
 * claims and Admission issues the tickets).
 */
function floorSliceTicketingStandIn(): ShowcaseSlice
{
    return new class implements ShowcaseSlice
    {
        public function setUp(ShowcaseContext $context): void {}

        public function seed(ShowcasePhase $phase, ShowcaseEvent $event, ShowcaseContext $context): void
        {
            $sales = floorSliceSales($event->stage);
            $eventId = $event->event->getKey();

            if ($phase === ShowcasePhase::Catalogue && $sales['seats'] !== []) {
                $category = ResourceType::query()->where('event_id', $eventId)->where('slug', Saalplan::CATEGORY_SLUG)->sole()->getKey();
                $seat = fn (string $role, SeatingMode $mode): array => [
                    new GrantData(kind: GrantKind::Admission, role: $role, quantity: 1),
                    new GrantData(kind: GrantKind::Seating, role: 'seat', quantity: 1, resourceTypeIds: [$category], seatingMode: $mode),
                ];

                RegistrationType::factory()->forEvent($eventId)->withGrants($seat('visitor', SeatingMode::Pick))->create(['name' => 'Sitzplatz']);
                RegistrationType::factory()->forEvent($eventId)->withGrants($seat('crew', SeatingMode::Assign))->create(['name' => 'Crew']);
                RegistrationType::factory()->forEvent($eventId)->rowTicket(admissions: 8, min: 6, max: 10, categoryIds: [$category])->create(['name' => '10er Reihe']);
            }

            if ($phase !== ShowcasePhase::Sales) {
                return;
            }

            $orders = [
                ...array_map(fn (int|string $who): array => ['Sitzplatz', $who], $sales['seats']),
                ...array_map(fn (int $who): array => ['Crew', $who], $sales['crew']),
                ...array_map(fn (int|string $who): array => ['10er Reihe', $who], $sales['rows']),
            ];
            $system = app(ActionDispatcher::class)->as(Actor::system('registration:showcase-test'));

            foreach ($orders as $index => [$typeName, $who]) {
                $type = RegistrationType::query()->where('event_id', $eventId)->where('name', $typeName)->sole();

                $context->clock()->at($event->spread(ShowcasePhase::Sales, $index, count($orders)), fn () => $system->dispatch(
                    SubmitRegistration::class,
                    $type,
                    floorSlicePerson($context, $who)->getKey(),
                    new SubmitRegistrationData(organizationName: null, billingRecipientName: null, billingEmail: null),
                ));
            }
        }

        public function finish(ShowcaseContext $context): void {}
    };
}

/**
 * Holders in `Entries`: every single ticket to its buyer; Ben's row to Ben
 * and five members (members 146–150), two tickets left open; another
 * clan's first ticket to its buyer.
 */
function floorSliceAdmissionStandIn(): ShowcaseSlice
{
    return new class implements ShowcaseSlice
    {
        public function setUp(ShowcaseContext $context): void {}

        public function seed(ShowcasePhase $phase, ShowcaseEvent $event, ShowcaseContext $context): void
        {
            if ($phase !== ShowcasePhase::Entries) {
                return;
            }

            $system = app(ActionDispatcher::class)->as(Actor::system('admission:showcase-test'));
            $ben = (string) $context->persona(Persona::Ben)->getKey();

            foreach (Registration::query()->where('event_id', $event->event->getKey())->get() as $registration) {
                $tickets = Admission::query()->where('registration_id', $registration->getKey())->orderBy('id')->get();
                $buyer = (string) $registration->registrant_user_id;
                $holders = [$buyer];

                if ($buyer === $ben) {
                    $holders = [$ben, ...array_map(fn (int $member): string => (string) $context->members()->get($member - 1)->getKey(), range(146, 150))];
                }

                foreach ($holders as $index => $holder) {
                    $ticket = $tickets->get($index);

                    if ($ticket !== null && $ticket->holder_user_id === null) {
                        $system->dispatch(AssignHolder::class, $ticket, $holder, AssignHolder::ACTOR_MANAGER, $buyer);
                    }
                }
            }
        }

        public function finish(ShowcaseContext $context): void {}
    };
}

function floorSliceEvent(ShowcaseStage $stage): Event
{
    return $stage === ShowcaseStage::Live
        ? Event::query()->where('slug', 'like', ShowcaseStage::LIVE_SLUG_PREFIX.'%')->sole()
        : Event::query()->where('slug', $stage->slug(CarbonImmutable::now()))->sole();
}

function floorSlicePlan(ShowcaseStage $stage): Plan
{
    return Plan::query()->where('event_id', floorSliceEvent($stage)->getKey())->where('name', Saalplan::NAME)->sole();
}

function floorSliceUser(int|string $who): User
{
    return is_int($who)
        ? User::query()->where('email', ShowcasePeopleSeeder::memberEmail($who))->sole()
        : User::query()->where('email', Persona::from($who)->email())->sole();
}

/**
 * @return array<string, int>
 */
function floorSliceCounts(): array
{
    return [
        'plans' => Plan::query()->count(),
        'places' => Resource::query()->count(),
        'rows' => SeatRow::query()->count(),
        'stations' => Station::query()->count(),
        'views' => PlanViewPreset::query()->count(),
        'bookings' => ResourceBooking::query()->count(),
        'categories' => ResourceType::query()->count(),
        'teams' => Team::query()->count(),
        'shifts' => Shift::query()->count(),
        'assignments' => Assignment::query()->count(),
    ];
}

it('lays the Saalplan out on every event, published where the event is public', function () {
    $stages = [ShowcaseStage::Archived, ShowcaseStage::Concluded, ShowcaseStage::Live, ShowcaseStage::Presale, ShowcaseStage::Announced, ShowcaseStage::Planning, ShowcaseStage::Cancelled];

    foreach ($stages as $stage) {
        $plan = floorSlicePlan($stage);
        $places = Resource::query()->where('plan_id', $plan->getKey())->get();
        $rows = SeatRow::query()->where('plan_id', $plan->getKey())->orderBy('label')->get();
        $category = ResourceType::query()->where('event_id', $plan->event_id)->sole();

        expect($category->name)->toBe('Sitzplatz')
            ->and($category->slug)->toBe('sitzplatz')
            ->and($places)->toHaveCount(176)
            ->and($places->pluck('resource_type_id')->unique()->all())->toBe([$category->getKey()])
            ->and($places->where('accessible', true)->pluck('ref')->sort()->values()->all())->toBe(['S-01', 'S-02', 'S-07', 'S-08'])
            // Island G on Vorverkauf, and on Planung's copy of it.
            ->and($places->where('blocked', true)->count())->toBe(in_array($stage, [ShowcaseStage::Presale, ShowcaseStage::Planning], true) ? 20 : 0)
            ->and($rows->pluck('label')->all())->toBe(collect(Saalplan::BLOCKS)->flatMap(fn (string $block): array => ["Reihe {$block}1", "Reihe {$block}2"])->all())
            ->and($rows->every(fn (SeatRow $row): bool => $row->seat_count === 10))->toBeTrue()
            ->and($rows->where('groups_only', true)->pluck('label')->all())->toBe(['Reihe B1', 'Reihe B2', 'Reihe C1', 'Reihe C2'])
            ->and($plan->published_at === null)->toBe($stage === ShowcaseStage::Planning)
            ->and($places->every(fn (Resource $place): bool => $place->is_published === ($stage !== ShowcaseStage::Planning)))->toBeTrue();
    }

    // The island G on Vorverkauf, and Reihe A1 made of A-01 … A-10.
    $presale = floorSlicePlan(ShowcaseStage::Presale);
    $a1 = SeatRow::query()->where('plan_id', $presale->getKey())->where('label', 'Reihe A1')->sole();

    expect(Resource::query()->where('plan_id', $presale->getKey())->where('blocked', true)->pluck('ref')->every(fn (string $ref): bool => str_starts_with($ref, 'G-')))->toBeTrue()
        ->and(Resource::query()->where('seat_row_id', $a1->getKey())->orderBy('seat_row_position')->pluck('ref')->all())
        ->toBe(['A-01', 'A-02', 'A-03', 'A-04', 'A-05', 'A-06', 'A-07', 'A-08', 'A-09', 'A-10']);

    // The Turniertag is at the second venue, every other event in the Demo-Halle.
    expect(floorSlicePlan(ShowcaseStage::Cancelled)->venue_id)->toBe(Venue::query()->where('name', ShowcaseBrandSeeder::SECOND_VENUE)->value('id'))
        ->and(floorSlicePlan(ShowcaseStage::Presale)->venue_id)->toBe(Venue::query()->where('name', ShowcaseBrandSeeder::MAIN_VENUE)->value('id'));
});

it('draws the five stations, the saved views on Vorverkauf and Live, and copies Vorverkauf for Planung', function () {
    foreach ([ShowcaseStage::Presale, ShowcaseStage::Planning] as $stage) {
        $plan = floorSlicePlan($stage);
        $stations = Station::query()->where('plan_id', $plan->getKey())->get()->keyBy('name');

        expect($stations->map(fn (Station $station): string => $station->type->value)->sortKeys()->all())->toBe([
            'Abholung' => StationType::Pickup->value,
            'Einlass' => StationType::Checkin->value,
            'Infopoint' => StationType::Infopoint->value,
            'Kaffeebar' => StationType::CoffeeBar->value,
            'Turnierleitung' => StationType::TournamentDesk->value,
        ])
            ->and($stations->every(fn (Station $station): bool => $station->active && $station->is_published === ($stage !== ShowcaseStage::Planning)))->toBeTrue()
            ->and((float) $stations['Turnierleitung']->heading_degrees)->toBe(180.0);
    }

    foreach ([ShowcaseStage::Presale, ShowcaseStage::Live] as $stage) {
        $plan = floorSlicePlan($stage);
        $views = PlanViewPreset::query()->where('plan_id', $plan->getKey())->get()->keyBy('name');

        expect($views->keys()->sort()->values()->all())->toBe(['Blick von der Turnierleitung', 'Clan-Bereich', 'Gesamtansicht', 'Kaffeebar und Einzelplätze'])
            ->and($views['Blick von der Turnierleitung']->station_id)->toBe(Station::query()->where('plan_id', $plan->getKey())->where('name', 'Turnierleitung')->value('id'))
            ->and($views['Blick von der Turnierleitung']->quarter_turns)->toBe(2)
            ->and($views['Gesamtansicht']->created_by)->toBe((string) floorSliceUser(ShowcaseCrew::LEAD_MEMBER)->getKey());
    }

    expect(PlanViewPreset::query()->whereIn('plan_id', [floorSlicePlan(ShowcaseStage::Concluded)->getKey(), floorSlicePlan(ShowcaseStage::Planning)->getKey()])->count())->toBe(0);

    // Planung's draft is a copy: every element names the Vorverkauf element it came from.
    $source = collect(floorSlicePlan(ShowcaseStage::Presale)->document->elements)->keyBy('id');
    $copy = collect(floorSlicePlan(ShowcaseStage::Planning)->document->elements);

    expect($copy)->toHaveCount($source->count())
        ->and($copy->every(fn ($element): bool => $source->has((string) $element->originId) && $source[$element->originId]->ref === $element->ref))->toBeTrue()
        ->and($copy->pluck('id')->intersect($source->keys())->all())->toBe([]);
});

it('reserves the Orga-Tisch and seats about sixty percent of the single tickets', function () {
    $lead = (string) floorSliceUser(ShowcaseCrew::LEAD_MEMBER)->getKey();

    foreach ([ShowcaseStage::Presale, ShowcaseStage::Live] as $stage) {
        $event = floorSliceEvent($stage);
        $orga = ResourceBooking::query()
            ->where('holder_type', ResourceBooking::HOLDER_OPERATOR)
            ->whereIn('resource_id', Resource::query()->where('plan_id', floorSlicePlan($stage)->getKey())->whereIn('ref', Saalplan::ORGA_TABLE_REFS)->pluck('id'))
            ->where('state', BookingState::Confirmed->value)
            ->get();

        expect($orga)->toHaveCount(4)
            ->and($orga->pluck('holder_id')->unique()->all())->toBe([$lead]);

        $singles = ResourceClaim::query()->where('event_id', $event->getKey())->whereNull('row_seats_min')->get();
        $tickets = ResourceAdmission::query()->whereIn('registration_id', $singles->pluck('registration_id'))->get();
        $seated = ResourceBooking::query()
            ->whereIn('admission_id', $tickets->pluck('id'))
            ->whereIn('state', BookingState::occupyingValues())
            ->count();

        // 20 seat tickets and 2 crew tickets: the crew and two people placed by
        // the organisers, three of every five of the rest.
        expect($tickets)->toHaveCount(22)
            ->and($seated)->toBeGreaterThanOrEqual(13)->toBeLessThanOrEqual(16)
            ->and($singles->where('state', ClaimState::Unplaced)->count())->toBeGreaterThan(0);

        foreach (['anna', 'david'] as $persona) {
            $claim = $singles->firstWhere('registrant_user_id', floorSliceUser($persona)->getKey());

            expect($claim?->refresh()->state)->toBe(ClaimState::Placed);
        }

        // The organisers placed the crew (assign mode) and two people on accessible places.
        $byOrganisers = $singles->filter(fn (ResourceClaim $claim): bool => $claim->refresh()->operator_changed_at !== null);
        $accessible = ResourceBooking::query()
            ->whereIn('claim_id', $singles->pluck('id'))
            ->whereIn('state', BookingState::occupyingValues())
            ->whereIn('resource_id', Resource::query()->where('plan_id', floorSlicePlan($stage)->getKey())->where('accessible', true)->pluck('id'))
            ->count();

        expect($byOrganisers)->toHaveCount(4)
            ->and($accessible)->toBe(2);
    }

    // Back then, too: seats picked before the event, locked once it concluded.
    $concluded = floorSliceEvent(ShowcaseStage::Concluded);
    $picked = ResourceBooking::query()
        ->whereIn('claim_id', ResourceClaim::query()->where('event_id', $concluded->getKey())->pluck('id'))
        ->where('state', BookingState::Confirmed->value)
        ->get();

    expect($picked->count())->toBeGreaterThanOrEqual(7)
        ->and($picked->every(fn (ResourceBooking $booking): bool => $booking->created_at->lessThan($concluded->startsAtInstant())))->toBeTrue()
        ->and(ClosedEventSeats::isClosed($concluded->brand_id, $concluded->getKey()))->toBeTrue();
});

it('puts Bens Clan on Reihe B1 at Vorverkauf and moves it to Reihe C1 at Live, with unpicked holders', function () {
    $ben = (string) floorSliceUser('ben')->getKey();

    foreach ([[ShowcaseStage::Presale, 'Reihe B1'], [ShowcaseStage::Live, 'Reihe C1']] as [$stage, $label]) {
        $event = floorSliceEvent($stage);
        $claim = ResourceClaim::query()->where('event_id', $event->getKey())->where('registrant_user_id', $ben)->whereNotNull('row_seats_min')->sole();
        $tickets = ResourceAdmission::query()->where('registration_id', $claim->registration_id)->get();
        $bound = ResourceBooking::query()->where('claim_id', $claim->getKey())->whereIn('state', BookingState::occupyingValues())->whereNotNull('admission_id')->pluck('admission_id');

        expect(SeatRow::query()->find($claim->seat_row_id)?->label)->toBe(ShowcaseSeating::benRow($stage))->toBe($label)
            ->and($claim->group_name)->toBe('Bens Clan')
            ->and($claim->state)->toBe(ClaimState::Placed)
            ->and(ResourceBooking::query()->where('claim_id', $claim->getKey())->whereIn('state', BookingState::occupyingValues())->count())->toBe(10)
            // Ben and three of his five holders picked; two holders and two
            // unassigned tickets have no seat yet.
            ->and($bound)->toHaveCount(4)
            ->and($tickets->firstWhere('holder_user_id', $ben)?->getKey())->toBeIn($bound->all())
            ->and($tickets->whereNotNull('holder_user_id')->count())->toBe(6)
            ->and($tickets->whereNull('holder_user_id')->count())->toBe(2);
    }

    // At Live the other clan bought first and kept Reihe B1; Ben's checkout
    // took Reihe B2, which the organisers' move gave back for Reihe C1.
    $live = floorSliceEvent(ShowcaseStage::Live);
    $bens = ResourceClaim::query()->where('event_id', $live->getKey())->where('registrant_user_id', $ben)->sole();
    $other = ResourceClaim::query()->where('event_id', $live->getKey())->whereNotNull('row_seats_min')->where('registrant_user_id', '!=', $ben)->sole();
    $b2 = SeatRow::query()->where('plan_id', floorSlicePlan(ShowcaseStage::Live)->getKey())->where('label', 'Reihe B2')->sole();
    $left = ResourceBooking::query()
        ->where('claim_id', $bens->getKey())
        ->where('state', BookingState::Released->value)
        ->whereIn('resource_id', Resource::query()->where('seat_row_id', $b2->getKey())->pluck('id'))
        ->count();

    expect(SeatRow::query()->find($other->seat_row_id)?->label)->toBe('Reihe B1')
        ->and($left)->toBe(10);
});

it('staffs Vorverkauf with every assignment state, one cancelled and one unpublished shift', function () {
    $event = floorSliceEvent(ShowcaseStage::Presale);
    $teams = Team::query()->where('event_id', $event->getKey())->orderBy('name')->pluck('name')->all();
    $shifts = Shift::query()->where('event_id', $event->getKey())->get()->keyBy('title');
    $assignments = Assignment::query()->whereIn('shift_id', $shifts->pluck('id'))->get();
    $clara = (string) floorSliceUser('clara')->getKey();

    expect($teams)->toBe(['Auf- und Abbau', 'Bar', 'Einlass', 'Technik', 'Turnierleitung'])
        ->and($shifts)->toHaveCount(11)
        ->and($shifts['Nachtbar']->cancelled_at)->not->toBeNull()
        ->and($shifts['Abbau']->published_at)->toBeNull()
        ->and($shifts->whereNotNull('published_at')->count())->toBe(10)
        ->and($assignments->pluck('state')->map(fn (AssignmentState $state): string => $state->value)->unique()->sort()->values()->all())
        ->toBe(['accepted', 'declined', 'offered', 'released']);

    // Clara claimed the Saturday door shift and gave the build-up back herself.
    $claraOnShifts = $assignments->where('user_id', $clara)->mapWithKeys(fn (Assignment $assignment): array => [$shifts->firstWhere('id', $assignment->shift_id)->title => $assignment->state])->all();
    $givenBack = $assignments->first(fn (Assignment $assignment): bool => $assignment->user_id === $clara && $assignment->state === AssignmentState::Released);

    expect($claraOnShifts)->toBe(['Aufbau' => AssignmentState::Released, 'Einlass Samstag' => AssignmentState::Accepted])
        ->and(AuditLogEntry::query()->where('subject_id', $givenBack->getKey())->where('action', 'staffing.released')->value('actor_user_id'))->toBe($clara);

    // Roles open, partly filled and fully staffed.
    $roles = ShiftRole::query()->whereIn('shift_id', $shifts->whereNull('cancelled_at')->pluck('id'))->get();

    expect($roles->filter(fn (ShiftRole $role): bool => $role->filledHeadcount() >= $role->required_headcount)->count())->toBeGreaterThanOrEqual(2)
        ->and($roles->filter(fn (ShiftRole $role): bool => $role->filledHeadcount() === 0)->count())->toBeGreaterThanOrEqual(2)
        ->and($roles->filter(fn (ShiftRole $role): bool => $role->filledHeadcount() > 0 && $role->filledHeadcount() < $role->required_headcount)->count())->toBeGreaterThanOrEqual(2);
});

it('has Clara and Hanna on duty now at Live and lists the crew in the public section', function () {
    $event = floorSliceEvent(ShowcaseStage::Live);
    $now = CarbonImmutable::now();
    $onDuty = fn (string $persona): bool => Assignment::query()
        ->join('shifts', 'shifts.id', '=', 'assignments.shift_id')
        ->where('shifts.event_id', $event->getKey())
        ->where('assignments.user_id', floorSliceUser($persona)->getKey())
        ->where('assignments.state', AssignmentState::Accepted->value)
        ->where('shifts.starts_at', '<=', $now)
        ->where('shifts.ends_at', '>', $now)
        ->exists();

    expect($onDuty('clara'))->toBeTrue()
        ->and($onDuty('hanna'))->toBeTrue();

    $section = app(CrewSection::class)->forEvent($event->getKey(), $event->brand_id, $now);
    $einlass = collect($section?->teams)->firstWhere('name', 'Einlass');
    $clara = collect($einlass?->members)->firstWhere('handle', Persona::Clara->username());

    expect(collect($section?->teams)->pluck('name')->all())->toBe(['Auf- und Abbau', 'Bar', 'Einlass', 'Technik', 'Turnierleitung', null])
        ->and($clara?->onDutyNow)->toBeTrue()
        // Hanna's profile is internal: she works the door but is not listed.
        ->and(collect($einlass?->members)->pluck('handle')->all())->not->toContain(Persona::Hanna->username());

    // Released and given back during the event; accepted shifts made Admission issue crew badges.
    $states = Assignment::query()->whereIn('shift_id', Shift::query()->where('event_id', $event->getKey())->pluck('id'))->get();

    expect($states->where('state', AssignmentState::Released)->pluck('user_id')->sort()->values()->all())
        ->toBe(collect([41, 44])->map(fn (int $member): string => (string) floorSliceUser($member)->getKey())->sort()->values()->all())
        ->and(Admission::query()->where('event_id', $event->getKey())->where('holder_user_id', floorSliceUser('clara')->getKey())->whereNull('registration_id')->exists())->toBeTrue();
});

it('keeps the history of past events, Planung teams without shifts and cancels the Turniertag shifts', function () {
    $concluded = floorSliceEvent(ShowcaseStage::Concluded);
    $history = Assignment::query()->whereIn('shift_id', Shift::query()->where('event_id', $concluded->getKey())->pluck('id'))->get();

    expect($history->where('state', AssignmentState::Accepted)->count())->toBeGreaterThanOrEqual(15)
        ->and($history->where('state', AssignmentState::Released))->toHaveCount(1)
        ->and($history->every(fn (Assignment $assignment): bool => $assignment->created_at->lessThan($concluded->startsAtInstant())))->toBeTrue();

    $planning = floorSliceEvent(ShowcaseStage::Planning);

    expect(Team::query()->where('event_id', $planning->getKey())->count())->toBe(5)
        ->and(Shift::query()->where('event_id', $planning->getKey())->count())->toBe(0)
        ->and(Team::query()->where('event_id', floorSliceEvent(ShowcaseStage::Announced)->getKey())->count())->toBe(0);

    $cancelled = Shift::query()->where('event_id', floorSliceEvent(ShowcaseStage::Cancelled)->getKey())->get();

    expect($cancelled)->toHaveCount(2)
        ->and($cancelled->every(fn (Shift $shift): bool => $shift->cancelled_at !== null))->toBeTrue()
        ->and(Assignment::query()->whereIn('shift_id', $cancelled->pluck('id'))->where('state', '!=', AssignmentState::Released->value)->count())->toBe(0);
});

it('writes nothing on a second run', function () {
    $before = floorSliceCounts();

    [$exitCode] = runShowcaseSeedForTest();
    app(BrandContext::class)->set(showcaseBrandForTest());

    expect($exitCode)->toBe(0)
        ->and(floorSliceCounts())->toBe($before);
});
