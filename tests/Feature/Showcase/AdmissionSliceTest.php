<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Database\Seeders\Demo\Showcase\Admission\ShowcaseAttendance;
use Database\Seeders\Demo\Showcase\Admission\ShowcaseEntrance;
use Database\Seeders\Demo\Showcase\Admission\ShowcaseHolders;
use Database\Seeders\Demo\Showcase\Persona;
use Database\Seeders\Demo\Showcase\ShowcaseBrandSeeder;
use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcasePhase;
use Database\Seeders\Demo\Showcase\ShowcaseSlice;
use Database\Seeders\Demo\Showcase\ShowcaseStage;
use Database\Seeders\Demo\Showcase\Slices\ShowcaseCompetitionSlice;
use Database\Seeders\Demo\Showcase\Slices\ShowcaseFloorSlice;
use Database\Seeders\Demo\Showcase\Slices\ShowcaseOperationsSlice;
use Database\Seeders\Demo\Showcase\Slices\ShowcaseProgrammeSlice;
use Database\Seeders\Demo\Showcase\Slices\ShowcaseTicketingSlice;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Admission\Actions\IssueCrewAdmission;
use Konventix\Admission\Actions\SendClaimLink;
use Konventix\Admission\Actions\UnassignHolder;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Enums\CheckInResult;
use Konventix\Admission\Enums\CheckpointKind;
use Konventix\Admission\Enums\ReentryPolicy as AdmissionReentryPolicy;
use Konventix\Admission\Exceptions\EventClosedException;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\AdmissionClaimLink;
use Konventix\Admission\Models\BadgeIssuance;
use Konventix\Admission\Models\BadgeTemplate;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Models\EntranceEventProfile;
use Konventix\Admission\Models\EntranceSigningKey;
use Konventix\Admission\Models\EventPresence;
use Konventix\Admission\Models\EventStation;
use Konventix\Event\Enums\ReentryPolicy;
use Konventix\Event\Models\Event;
use Konventix\Event\Models\EventHubLayout;
use Konventix\Event\Models\Venue;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Enums\MessageStatus;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Hub\HubCatalogue;
use Konventix\Platform\Models\MediaUsage;
use Konventix\Registration\Actions\SubmitRegistration;
use Konventix\Registration\Data\GrantData;
use Konventix\Registration\Data\SubmitRegistrationData;
use Konventix\Registration\Enums\GrantKind;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Resources\Events\StationChanged;

/*
 * The showcase's admission slice (SC-A2, #641): doors, holders, check-ins
 * and the event extras, seeded once for the whole file. The Floor and the
 * Ticketing slices are still stubs on this branch, so two stand-ins put in
 * place what the slice reads by the fixed names of the interfaces table:
 * Floor's stations ("Einlass", "Infopoint", "Abholung", … through Resources'
 * `StationChanged`) and crew badges (`IssueCrewAdmission`, what an accepted
 * shift issues), Ticketing's types "Sitzplatz", "Besuch" and "10er Reihe"
 * with their orders. Competition, Programme and Operations are stubbed, so
 * the file pins Admission alone; ShowcaseIntegrationTest runs the real
 * slices together.
 */
beforeEach(function (): void {
    Storage::fake(mediaDiskNameForTest());
    stubShowcaseSlicesForTest([ShowcaseCompetitionSlice::class, ShowcaseProgrammeSlice::class, ShowcaseOperationsSlice::class]);

    seedShowcaseOncePerFileForTest($this, before: function (): void {
        app()->instance(ShowcaseFloorSlice::class, admissionSliceFloorStandInForTest());
        app()->instance(ShowcaseTicketingSlice::class, admissionSliceTicketingStandInForTest());
    });

    app(BrandContext::class)->set(showcaseBrandForTest());
});

/**
 * Floor's share as the admission slice reads it: the plan's five stations
 * (unpublished at the Planung, none at the Turniertag's gym) and the crew of
 * the live edition and the Rückblick.
 */
function admissionSliceFloorStandInForTest(): ShowcaseSlice
{
    return new class implements ShowcaseSlice
    {
        public function setUp(ShowcaseContext $context): void {}

        public function seed(ShowcasePhase $phase, ShowcaseEvent $event, ShowcaseContext $context): void
        {
            if ($phase === ShowcasePhase::Floor && ! in_array($event->stage, [ShowcaseStage::Cancelled, ShowcaseStage::Announced], true)) {
                $planId = (string) Str::ulid();

                foreach (['Einlass' => 'checkin', 'Infopoint' => 'infopoint', 'Turnierleitung' => 'tournament_desk', 'Kaffeebar' => 'coffee_bar', 'Abholung' => 'pickup'] as $name => $type) {
                    event(new StationChanged(
                        stationId: (string) Str::ulid(),
                        planId: $planId,
                        eventId: $event->event->getKey(),
                        brandId: $context->brand()->getKey(),
                        name: $name,
                        type: $type,
                        active: true,
                        published: $event->stage !== ShowcaseStage::Planning,
                        removed: false,
                    ));
                }
            }

            $crew = match ($event->stage) {
                ShowcaseStage::Live => [$context->persona(Persona::Clara), $context->persona(Persona::Hanna), $context->members()[140], $context->members()[141]],
                ShowcaseStage::Concluded => [$context->persona(Persona::Clara)],
                default => [],
            };

            if ($phase === ShowcasePhase::Catalogue) {
                foreach ($crew as $member) {
                    $context->as('admission')->dispatch(IssueCrewAdmission::class, (string) Str::ulid(), $event->event->getKey(), $context->brand()->getKey(), $member->getKey(), 'crew');
                }
            }
        }

        public function finish(ShowcaseContext $context): void {}
    };
}

/**
 * Ticketing's share: "Sitzplatz", "Besuch" (up to four) and, at the
 * Vorverkauf and the live edition, Ben's "10er Reihe" (ten tickets), free and
 * confirmed at submission, bought over the Sales window.
 */
function admissionSliceTicketingStandInForTest(): ShowcaseSlice
{
    return new class implements ShowcaseSlice
    {
        public function setUp(ShowcaseContext $context): void {}

        public function seed(ShowcasePhase $phase, ShowcaseEvent $event, ShowcaseContext $context): void
        {
            $eventId = $event->event->getKey();
            $members = $context->members();
            $personas = fn (Persona ...$keys): array => array_map(fn (Persona $key): User => $context->persona($key), $keys);
            $buyers = match ($event->stage) {
                ShowcaseStage::Live => [...$personas(Persona::Anna, Persona::David), ...$members->slice(0, 24)->all()],
                ShowcaseStage::Presale => [...$personas(Persona::Anna, Persona::David), ...$members->slice(29, 8)->all()],
                ShowcaseStage::Concluded => [$context->persona(Persona::Anna), ...$members->slice(0, 20)->all()],
                ShowcaseStage::Archived => $members->slice(0, 8)->all(),
                ShowcaseStage::Cancelled => $members->slice(39, 3)->all(),
                default => [],
            };
            $family = match ($event->stage) {
                ShowcaseStage::Live => $members[24],
                ShowcaseStage::Presale => $members[37],
                ShowcaseStage::Concluded => $members[20],
                default => null,
            };
            $withRow = in_array($event->stage, [ShowcaseStage::Live, ShowcaseStage::Presale], true);

            if ($phase === ShowcasePhase::Catalogue && $buyers !== []) {
                $grant = fn (int $quantity): array => [new GrantData(kind: GrantKind::Admission, role: 'visitor', quantity: $quantity)];

                RegistrationType::factory()->forEvent($eventId)->withGrants($grant(1))->create(['name' => 'Sitzplatz']);
                RegistrationType::factory()->forEvent($eventId)->withGrants($grant(1))->maxQuantityPerRegistration(4)->create(['name' => 'Besuch']);

                if ($withRow) {
                    RegistrationType::factory()->forEvent($eventId)->withGrants($grant(10))->create(['name' => ShowcaseHolders::ROW_TICKET]);
                }
            }

            if ($phase !== ShowcasePhase::Sales || $buyers === []) {
                return;
            }

            $type = fn (string $name): RegistrationType => RegistrationType::query()->where('event_id', $eventId)->where('name', $name)->sole();
            $orders = [...array_map(fn (User $buyer): array => [$type('Sitzplatz'), $buyer, 1], $buyers)];

            if ($family !== null) {
                $orders[] = [$type('Besuch'), $family, 2];
            }

            if ($withRow) {
                $orders[] = [$type(ShowcaseHolders::ROW_TICKET), $context->persona(Persona::Ben), 1];
            }

            foreach ($orders as $index => [$registrationType, $buyer, $quantity]) {
                $context->clock()->at($event->spread(ShowcasePhase::Sales, $index, count($orders)), fn () => $context->as('registration')->dispatch(
                    SubmitRegistration::class,
                    $registrationType,
                    $buyer->getKey(),
                    new SubmitRegistrationData(organizationName: null, billingRecipientName: null, billingEmail: null, quantity: $quantity),
                ));
            }
        }

        public function finish(ShowcaseContext $context): void {}
    };
}

function admissionSliceEventForTest(ShowcaseStage $stage): Event
{
    return $stage === ShowcaseStage::Live
        ? Event::query()->where('slug', 'like', ShowcaseStage::LIVE_SLUG_PREFIX.'%')->sole()
        : Event::query()->where('slug', $stage->slug(now()))->sole();
}

function admissionSlicePersonaForTest(Persona $persona): User
{
    return User::query()->where('email', $persona->email())->sole();
}

/**
 * The standing check-ins of an event's tickets, newest direction per ticket.
 *
 * @return array<string, string> admission id => last accepted direction
 */
function admissionSliceLastDirectionsForTest(Event $event): array
{
    return CheckIn::query()
        ->whereIn('admission_id', Admission::query()->where('event_id', $event->getKey())->select('id'))
        ->standing()
        ->orderBy('scanned_at')
        ->get()
        ->mapWithKeys(fn (CheckIn $checkIn): array => [$checkIn->admission_id => $checkIn->direction])
        ->all();
}

it('pairs the doors with the plan\'s stations, the tablets and the badges', function () {
    $live = admissionSliceEventForTest(ShowcaseStage::Live);
    $doors = Checkpoint::query()->where('event_id', $live->getKey())->where('kind', CheckpointKind::Door->value)->get()->keyBy('name');
    $station = fn (?string $id): ?string => $id === null ? null : EventStation::query()->find($id)?->name;

    expect($doors->keys()->sort()->values()->all())->toBe([ShowcaseEntrance::PICKUP_DOOR, ShowcaseEntrance::CREW_DOOR, ShowcaseEntrance::MAIN_DOOR, ShowcaseEntrance::INFOPOINT_DOOR])
        ->and($station($doors[ShowcaseEntrance::MAIN_DOOR]->station_id))->toBe('Einlass')
        ->and($station($doors[ShowcaseEntrance::INFOPOINT_DOOR]->station_id))->toBe('Infopoint')
        ->and($station($doors[ShowcaseEntrance::PICKUP_DOOR]->station_id))->toBe('Abholung')
        ->and($doors[ShowcaseEntrance::PICKUP_DOOR]->hands_over_pickups)->toBeTrue()
        ->and($doors[ShowcaseEntrance::MAIN_DOOR]->hands_over_pickups)->toBeFalse()
        ->and($doors[ShowcaseEntrance::CREW_DOOR]->station_id)->toBeNull();

    // Two tablets and a revoked one at the main door, paired by Hanna.
    $tablets = EntranceDevice::query()->where('checkpoint_id', $doors[ShowcaseEntrance::MAIN_DOOR]->getKey())->get()->keyBy('label');

    expect($tablets->keys()->sort()->values()->all())->toBe(['Altes Einlass-Tablet', 'Einlass-Tablet 1', 'Einlass-Tablet 2'])
        ->and($tablets['Altes Einlass-Tablet']->revoked_at)->not->toBeNull()
        ->and($tablets['Einlass-Tablet 1']->revoked_at)->toBeNull()
        ->and($tablets['Einlass-Tablet 1']->created_by_user_id)->toBe(admissionSlicePersonaForTest(Persona::Hanna)->getKey())
        ->and($tablets['Einlass-Tablet 1']->expires_at->isFuture())->toBeTrue()
        ->and($tablets['Einlass-Tablet 1']->last_seen_at)->not->toBeNull();

    // The Vorverkauf is ready for the door; the Planung's plan is not
    // published, so its door stands at no station; the Rückblick's tablets
    // have long expired.
    $presaleDoors = Checkpoint::query()->where('event_id', admissionSliceEventForTest(ShowcaseStage::Presale)->getKey())->doors()->pluck('station_id', 'name');
    $planning = Checkpoint::query()->where('event_id', admissionSliceEventForTest(ShowcaseStage::Planning)->getKey())->doors()->sole();
    $pastTablet = EntranceDevice::query()->whereIn('checkpoint_id', Checkpoint::query()->where('event_id', admissionSliceEventForTest(ShowcaseStage::Concluded)->getKey())->select('id'))->first();

    expect($presaleDoors->keys()->sort()->values()->all())->toBe([ShowcaseEntrance::PICKUP_DOOR, ShowcaseEntrance::MAIN_DOOR])
        ->and($presaleDoors->filter()->count())->toBe(2)
        ->and($planning->name)->toBe(ShowcaseEntrance::MAIN_DOOR)
        ->and($planning->station_id)->toBeNull()
        ->and($pastTablet?->expires_at->isPast())->toBeTrue()
        ->and(Checkpoint::query()->where('event_id', admissionSliceEventForTest(ShowcaseStage::Announced)->getKey())->exists())->toBeFalse();

    // Door checks: a wristband at the first entry, at the Vorverkauf also a bag check at every entry.
    $checks = fn (ShowcaseStage $stage): array => collect(EntranceEventProfile::query()->where('event_id', admissionSliceEventForTest($stage)->getKey())->sole()->eventDoorChecks())
        ->map(fn ($check): string => "{$check['label']}:{$check['scope']}")->all();

    expect($checks(ShowcaseStage::Live))->toBe([ShowcaseEntrance::WRISTBAND_CHECK.':first_entry'])
        ->and($checks(ShowcaseStage::Presale))->toBe([ShowcaseEntrance::WRISTBAND_CHECK.':first_entry', ShowcaseEntrance::BAG_CHECK.':every_entry']);

    // A fallback badge on every event and a crew badge where a crew works,
    // their artwork recorded in the media library.
    $templates = BadgeTemplate::query()->get();
    $liveTemplates = $templates->where('event_id', $live->getKey())->keyBy('name');

    expect($templates->whereNull('role')->pluck('event_id')->unique())->toHaveCount(7)
        ->and($liveTemplates[ShowcaseEntrance::CREW_BADGE_TEMPLATE]->role)->toBe('crew')
        ->and($liveTemplates[ShowcaseEntrance::BADGE_TEMPLATE]->layout->logoMediaId)->not->toBeNull()
        ->and(MediaUsage::query()->where('module', 'admission')->where('entity_type', 'badge_template')->where('entity_id', $liveTemplates[ShowcaseEntrance::BADGE_TEMPLATE]->getKey())->count())->toBe(2)
        // The signing key the brand's codes are signed with.
        ->and(EntranceSigningKey::query()->whereNull('retired_at')->count())->toBe(1);

    // The Turniertag's gym has no plan here: the run says so instead of failing.
    expect(showcaseSeedOutputForTest())->toContain("demo-turniertag-abgesagt door Eingang Turnhalle without a station, Floor's station Einlass missing.");
});

it('fills in the venues, sets the live hub and lets the Rückblick in once per day', function () {
    $hall = Venue::query()->where('name', ShowcaseBrandSeeder::MAIN_VENUE)->sole();
    $gym = Venue::query()->where('name', ShowcaseBrandSeeder::SECOND_VENUE)->sole();

    expect($hall->opening_times)->toHaveCount(7)
        ->and($hall->parking_spots->pluck('label')->all())->toBe(['Parkplatz Hafen (P1)', 'Parkhaus Am Speicher'])
        ->and($hall->loading_zones->first()?->label)->toBe('Laderampe an der Rückseite')
        ->and($hall->image_media_ids)->toHaveCount(1)
        ->and($hall->primary_media_id)->toBe($hall->image_media_ids[0])
        ->and($hall->entry_latitude)->not->toBeNull()
        // The foundation's address and access notes stay.
        ->and($hall->address_line1)->toBe('Hafenstraße 12')
        ->and($hall->access_notes)->toStartWith('Einlass über das Haupttor')
        ->and($gym->parking_spots->pluck('label')->all())->toBe(['Schulparkplatz'])
        ->and($gym->image_media_ids)->toBe([]);

    $live = admissionSliceEventForTest(ShowcaseStage::Live);
    $layout = EventHubLayout::query()->where('event_id', $live->getKey())->sole();
    $keys = array_column($layout->cards, 'key');

    expect($keys[0])->toBe('agenda.now-next')
        ->and($keys)->toContain('admission.my-ticket-link')
        ->and(collect($layout->cards)->every(fn (array $card): bool => $card['visible']))->toBeTrue()
        ->and(count($keys))->toBe(count(app(HubCatalogue::class)->entries()))
        ->and($layout->hub_replaces_home)->toBeFalse()
        ->and(EventHubLayout::query()->count())->toBe(1);

    $rueckblick = admissionSliceEventForTest(ShowcaseStage::Concluded);

    expect($rueckblick->reentry_policy)->toBe(ReentryPolicy::OncePerDay)
        ->and(EntranceEventProfile::query()->where('event_id', $rueckblick->getKey())->sole()->reentry_policy)->toBe(AdmissionReentryPolicy::OncePerDay)
        ->and($live->reentry_policy)->toBe(ReentryPolicy::Unlimited);
});

it('names every buyer on their own ticket', function () {
    foreach ([ShowcaseStage::Live, ShowcaseStage::Presale, ShowcaseStage::Concluded, ShowcaseStage::Archived, ShowcaseStage::Cancelled] as $stage) {
        $event = admissionSliceEventForTest($stage);
        $single = Registration::query()->where('event_id', $event->getKey())->where('quantity', 1)
            ->whereHas('registrationType', fn ($query) => $query->where('name', 'Sitzplatz'))->get();

        expect($single)->not->toBeEmpty();

        foreach ($single as $registration) {
            $ticket = Admission::query()->where('registration_id', $registration->getKey())->sole();

            expect($ticket->holder_user_id)->toBe($registration->registrant_user_id, "{$stage->value}: {$registration->getKey()}");
        }
    }

    // The Rückblick's buyers named themselves minutes after buying, back then.
    $past = Admission::query()->where('event_id', admissionSliceEventForTest(ShowcaseStage::Concluded)->getKey())
        ->where('holder_user_id', admissionSlicePersonaForTest(Persona::Anna)->getKey())->sole();

    expect($past->updated_at->isBefore(CarbonImmutable::instance(admissionSliceEventForTest(ShowcaseStage::Concluded)->startsAtInstant())))->toBeTrue();
});

it('gives Ben\'s row five clan members and two open invitations', function (ShowcaseStage $stage) {
    $ben = admissionSlicePersonaForTest(Persona::Ben);
    $event = admissionSliceEventForTest($stage);
    $row = Registration::query()->where('event_id', $event->getKey())->where('registrant_user_id', $ben->getKey())->sole();
    $tickets = Admission::query()->where('registration_id', $row->getKey())->orderBy('id')->get();
    $holders = $tickets->pluck('holder_user_id')->filter();
    $live = AdmissionClaimLink::query()->whereIn('admission_id', $tickets->modelKeys())->whereNull('claimed_at')->whereNull('revoked_at')->get();
    $members = User::query()->whereIn('id', $holders)->where('email', 'like', 'demo-member-%')->count();

    expect($tickets)->toHaveCount(10)
        ->and($holders)->toHaveCount(6)
        ->and($holders->contains($ben->getKey()))->toBeTrue()
        ->and($members)->toBe(ShowcaseHolders::CLAN_MEMBERS)
        ->and($live)->toHaveCount(ShowcaseHolders::OPEN_INVITES)
        ->and($live->whereNotNull('intended_email'))->toHaveCount(1)
        ->and($live->whereNull('intended_email'))->toHaveCount(1)
        // Two tickets of the row are still unnamed and uninvited.
        ->and($tickets->whereNull('holder_user_id')->whereNotIn('id', $live->pluck('admission_id'))->count())->toBe(2);

    // The invitations went to the members' addresses through Messaging.
    $mailed = AdmissionClaimLink::query()->whereIn('admission_id', $tickets->modelKeys())->whereNotNull('intended_email')->pluck('intended_email');

    expect($mailed->every(fn (string $email): bool => str_starts_with($email, 'demo-member-')))->toBeTrue()
        // Logged as skipped: every showcase address is a reserved `.invalid` one (#293).
        ->and(MessageRecord::query()->where('template_key', SendClaimLink::TEMPLATE_KEY)->whereIn('recipient_email', $mailed)->where('status', MessageStatus::Skipped)->distinct()->count('recipient_email'))->toBe($mailed->unique()->count());
})->with([ShowcaseStage::Presale, ShowcaseStage::Live]);

it('takes a ticket back and hands it on, before the events close', function () {
    // The Vorverkauf: one clan member claimed, gave it back, and Ben invited
    // somebody else, still open.
    $ben = admissionSlicePersonaForTest(Persona::Ben);
    $presale = admissionSliceEventForTest(ShowcaseStage::Presale);
    $row = Registration::query()->where('event_id', $presale->getKey())->where('registrant_user_id', $ben->getKey())->sole();
    $links = AdmissionClaimLink::query()->whereIn('admission_id', Admission::query()->where('registration_id', $row->getKey())->select('id'))->get()->groupBy('admission_id');
    $changed = $links->first(fn ($rows): bool => $rows->count() === 2);

    expect($changed)->not->toBeNull()
        ->and($changed->whereNotNull('claimed_at'))->toHaveCount(1)
        ->and($changed->whereNull('claimed_at')->first()->intended_email)->not->toBe($changed->whereNotNull('claimed_at')->first()->intended_email)
        ->and(Admission::query()->find($changed->first()->admission_id)->holder_user_id)->toBeNull();

    // The Rückblick: the family's second ticket went to one friend, came back
    // and went to another, all before the doors opened.
    $rueckblick = admissionSliceEventForTest(ShowcaseStage::Concluded);
    $family = Registration::query()->where('event_id', $rueckblick->getKey())->where('quantity', 2)->sole();
    $second = Admission::query()->where('registration_id', $family->getKey())->where('holder_user_id', '!=', $family->registrant_user_id)->sole();
    $claims = AdmissionClaimLink::query()->where('admission_id', $second->getKey())->orderBy('claimed_at')->get();

    expect($claims)->toHaveCount(2)
        ->and($claims->pluck('claimed_by_user_id')->unique())->toHaveCount(2)
        ->and($claims->last()->claimed_by_user_id)->toBe($second->holder_user_id)
        ->and($claims->last()->claimed_at->isBefore(CarbonImmutable::instance($rueckblick->startsAtInstant())))->toBeTrue();
});

it('lets most of the live floor in over yesterday and today, with the door\'s other answers', function () {
    $live = admissionSliceEventForTest(ShowcaseStage::Live);
    $tickets = Admission::query()->where('event_id', $live->getKey())->get();
    $named = $tickets->whereNotNull('holder_user_id')->whereNotNull('registration_id');
    $directions = admissionSliceLastDirectionsForTest($live);
    $inside = array_keys(array_filter($directions, fn (string $direction): bool => $direction === 'in'));
    $rows = CheckIn::query()->whereIn('admission_id', $tickets->modelKeys())->orWhere(fn ($query) => $query->whereNull('admission_id')->whereIn('checkpoint_id', Checkpoint::query()->where('event_id', $live->getKey())->select('id')))->get();
    $anna = admissionSlicePersonaForTest(Persona::Anna);
    $annaTicket = $named->firstWhere('holder_user_id', $anna->getKey());

    // Most guests are in, some never came or went home, and the unnamed
    // tickets stay outside.
    $guestsInside = $named->whereIn('id', $inside)->count();

    expect($guestsInside)->toBeGreaterThan((int) floor($named->count() * 0.7))
        ->and($guestsInside)->toBeLessThan($named->count())
        ->and($directions[$annaTicket->getKey()] ?? null)->toBe('in')
        ->and(collect($directions)->filter(fn (string $direction): bool => $direction === 'out'))->not->toBeEmpty()
        ->and($tickets->whereNull('holder_user_id')->whereIn('id', array_keys($directions)))->toBeEmpty();

    // Scans over two days (one when the run is minutes after midnight), all
    // in the past, the event day stamped.
    $days = $rows->where('result', CheckInResult::Accepted)->pluck('event_day_id')->unique()->filter();
    $justAfterMidnight = now(ShowcaseStage::TIMEZONE)->lessThan(now(ShowcaseStage::TIMEZONE)->startOfDay()->addMinutes(10));

    expect($days)->toHaveCount($justAfterMidnight ? 1 : 2)
        ->and($rows->every(fn (CheckIn $row): bool => $row->scanned_at->isPast()))->toBeTrue();

    // The other answers of a door: a mangled code, Anna's Vorverkauf ticket,
    // an undone scan, the console desk in and out by Hanna.
    $hanna = admissionSlicePersonaForTest(Persona::Hanna);
    $consoleDoor = Checkpoint::query()->where('event_id', $live->getKey())->where('kind', CheckpointKind::Console->value)->sole();

    expect($rows->where('reason_code', 'invalid_signature'))->toHaveCount(3)
        ->and($rows->where('reason_code', 'wrong_event'))->toHaveCount(1)
        ->and($rows->whereNotNull('cancelled_at'))->toHaveCount(1)
        ->and($rows->where('checkpoint_id', $consoleDoor->getKey())->where('actor_user_id', $hanna->getKey())->where('direction', 'in'))->toHaveCount(2)
        ->and($rows->where('checkpoint_id', $consoleDoor->getKey())->where('direction', 'out'))->toHaveCount(1);

    // The first entry answered the wristband check.
    $wristband = collect(EntranceEventProfile::query()->where('event_id', $live->getKey())->sole()->eventDoorChecks())->firstWhere('label', ShowcaseEntrance::WRISTBAND_CHECK);
    $annaFirst = $rows->where('admission_id', $annaTicket->getKey())->where('result', CheckInResult::Accepted)->sortBy('scanned_at')->first();

    expect($annaFirst->conditions_checked)->toEqual([['key' => $wristband['key'], 'outcome' => 'confirmed', 'source' => 'event']])
        // Anna is on site: the hub is open to her.
        ->and(EventPresence::query()->where('event_id', $live->getKey())->where('user_id', $anna->getKey())->sole()->hub_access)->toBeTrue();

    // The crew came through the crew door before the doors opened, and its
    // badges were printed, the first one twice.
    $crew = $tickets->whereNotNull('assignment_id');
    $crewDoor = Checkpoint::query()->where('event_id', $live->getKey())->where('name', ShowcaseEntrance::CREW_DOOR)->sole();
    $badges = BadgeIssuance::query()->whereIn('admission_id', $crew->modelKeys())->get();

    expect($crew)->toHaveCount(4)
        ->and($rows->where('checkpoint_id', $crewDoor->getKey())->where('result', CheckInResult::Accepted))->toHaveCount(4)
        ->and($badges)->toHaveCount(ShowcaseAttendance::CREW_BADGES + 1)
        ->and($badges->where('reprint', true))->toHaveCount(1)
        ->and($badges->pluck('issued_by_user_id')->unique()->all())->toBe([$hanna->getKey()])
        // Hanna is crew, so her tablet's scans name her.
        ->and($rows->where('operator_user_id', $hanna->getKey()))->not->toBeEmpty();
});

it('writes the past doors under the travelled clock', function () {
    $rueckblick = admissionSliceEventForTest(ShowcaseStage::Concluded);
    $start = CarbonImmutable::instance($rueckblick->startsAtInstant());
    $end = CarbonImmutable::instance($rueckblick->endsAtInstant());
    $rows = CheckIn::query()->whereIn('admission_id', Admission::query()->where('event_id', $rueckblick->getKey())->select('id'))->get();

    expect($rows)->not->toBeEmpty()
        ->and($rows->every(fn (CheckIn $row): bool => $row->scanned_at->betweenIncluded($start->startOfDay(), $end)))->toBeTrue()
        // Written as they happened, not today.
        ->and($rows->every(fn (CheckIn $row): bool => $row->created_at->equalTo($row->scanned_at)))->toBeTrue()
        ->and($rows->whereNotNull('device_id')->count())->toBeGreaterThan(10)
        ->and($rows->where('actor_user_id', admissionSlicePersonaForTest(Persona::Hanna)->getKey()))->toHaveCount(2)
        // Once per day: back at the door the same night, and refused.
        ->and($rows->where('reason_code', 'reentry_not_permitted'))->toHaveCount(1)
        ->and($rows->where('direction', 'out')->count())->toBeGreaterThan(0)
        ->and($rows->where('result', CheckInResult::Accepted)->pluck('event_day_id')->unique()->filter()->count())->toBe(2);

    $archiv = admissionSliceEventForTest(ShowcaseStage::Archived);
    $archived = CheckIn::query()->whereIn('admission_id', Admission::query()->where('event_id', $archiv->getKey())->select('id'))->get();

    expect($archived)->not->toBeEmpty()
        ->and($archived->every(fn (CheckIn $row): bool => $row->scanned_at->isBefore(CarbonImmutable::instance($archiv->endsAtInstant()))))->toBeTrue()
        // Nothing scanned at the events whose doors never opened.
        ->and(CheckIn::query()->whereIn('admission_id', Admission::query()->where('event_id', admissionSliceEventForTest(ShowcaseStage::Presale)->getKey())->select('id'))->where('result', CheckInResult::Accepted)->exists())->toBeFalse();
});

it('shows the closed-event lock on the Rückblick\'s and the Archiv\'s tickets', function (ShowcaseStage $stage) {
    $event = admissionSliceEventForTest($stage);
    $registration = Registration::query()->where('event_id', $event->getKey())->where('quantity', 1)->orderBy('id')->firstOrFail();
    $buyer = User::query()->findOrFail($registration->registrant_user_id);
    $ticket = Admission::query()->where('registration_id', $registration->getKey())->sole();

    $this->actingAs($buyer)
        ->get('http://demo.localhost/my/registrations/'.$registration->getKey())
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page): void {
            $slot = collect($page->toArray()['props']['slots'])->firstWhere('component', 'admission/TicketManagerSlot');

            expect($slot['props']['manager']['eventClosed'] ?? null)->toBeTrue();
        });

    // The buyer can no longer take the ticket back (ADR-0092).
    expect(fn () => app(ActionDispatcher::class)->as(Actor::system('admission:test'))
        ->dispatch(UnassignHolder::class, $ticket, UnassignHolder::ACTOR_MANAGER, $buyer->getKey(), UnassignHolder::REASON_MANAGER))
        ->toThrow(EventClosedException::class);

    expect($ticket->refresh()->holder_user_id)->toBe($buyer->getKey())
        ->and($ticket->state)->toBe(AdmissionState::Assigned);
})->with([ShowcaseStage::Concluded, ShowcaseStage::Archived]);

it('changes nothing on a second run', function () {
    $count = fn (): array => [
        EntranceSigningKey::query()->count(),
        Checkpoint::query()->count(),
        EntranceDevice::query()->count(),
        BadgeTemplate::query()->count(),
        CheckIn::query()->count(),
        AdmissionClaimLink::query()->count(),
        EventHubLayout::query()->count(),
        Venue::query()->get()->map(fn (Venue $venue): string => json_encode([$venue->opening_times, $venue->parking_spots, $venue->updated_at]))->all(),
    ];
    $before = $count();

    [$exitCode] = runShowcaseSeedForTest();

    app(BrandContext::class)->set(showcaseBrandForTest());

    expect($exitCode)->toBe(0)
        ->and($count())->toBe($before);
});
