<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Database\Seeders\Demo\Showcase\Competition\ShowcaseCompetitions;
use Database\Seeders\Demo\Showcase\Competition\ShowcaseEntries;
use Database\Seeders\Demo\Showcase\Competition\ShowcasePlay;
use Database\Seeders\Demo\Showcase\Persona;
use Database\Seeders\Demo\Showcase\ShowcaseStage;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Konventix\Admission\Actions\UnassignHolder;
use Konventix\Admission\Enums\CheckInResult;
use Konventix\Admission\Enums\CheckpointKind;
use Konventix\Admission\Exceptions\EventClosedException;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\AdmissionClaimLink;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EventStation;
use Konventix\Commerce\Documents\CreditNoteDocumentRenderer;
use Konventix\Commerce\Documents\InvoiceDocumentRenderer;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\MatchResultReport;
use Konventix\Competition\Models\ScoreEntry;
use Konventix\Competition\Models\Stage;
use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Event\Models\Event;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Models\MatchSession;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Models\ChainStage;
use Konventix\Messaging\Models\NoticeGroup;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\BrandMenuItem;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\StaticPage;
use Konventix\Platform\Sales\EventCapacity;
use Konventix\Registration\Models\Registration;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\Resource;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\SeatRow;
use Konventix\Resources\Support\ClosedEventSeats;
use Konventix\Sponsoring\Models\Sponsor;
use Konventix\Staffing\Enums\AssignmentState;
use Konventix\Staffing\Models\Assignment;
use Konventix\Support\Enums\SupportRequestState;
use Konventix\Support\Models\SupportRequest;

/*
 * The complete showcase (0.36.0 integration pass): one `konventix:seed
 * --showcase` with all six real slices and no stand-in, shared by the file.
 * The slice files pin one slice each, with the others stubbed or stood in
 * for; this file proves they work as one: every STORY.md item that crosses a
 * slice boundary, no slice's "… skipped, … missing" note on a full run, a
 * second run that writes nothing, a roll-over that seeds the next live
 * edition completely, and the default and showcase seeds on one database.
 *
 * Before the seed, a "real" brand and the operator-wide rows a real
 * instance holds (footer, legal texts, theme catalogue, a favorite, a
 * support escalation stage and group) are put in place and snapshotted, as
 * staging has them. The invoice and credit-note PDFs are faked (the
 * `fakeShowcaseDocumentsForTest()` seam); one test renders a sample of the
 * seeded documents with the real renderers.
 */
beforeEach(function (): void {
    Storage::fake(mediaDiskNameForTest());
    Storage::fake((string) config('filesystems.exports_disk', 'exports'));
    fakeShowcaseDocumentsForTest();

    seedShowcaseOncePerFileForTest($this, before: function (): void {
        showcaseForeignFixtureForTest();

        $operator = Operator::query()->orderBy('created_at')->firstOrFail();
        ChainStage::query()->create(['operator_id' => $operator->getKey(), 'notice_type' => 'support.request-opened', 'position' => 1, 'delay_minutes' => 0, 'pause_at_night' => false]);
        NoticeGroup::query()->create(['operator_id' => $operator->getKey(), 'name' => 'Bereitschaft']);

        showcaseForeignSnapshotForTest(showcaseTableSnapshotForTest());
    });

    app(BrandContext::class)->set(showcaseBrandForTest());
});

function integrationEventForTest(ShowcaseStage $stage): Event
{
    return $stage === ShowcaseStage::Live
        ? Event::query()->where('slug', 'like', ShowcaseStage::LIVE_SLUG_PREFIX.'%')->orderByDesc('starts_at')->firstOrFail()
        : Event::query()->where('slug', $stage->slug(CarbonImmutable::now()))->sole();
}

function integrationPersonaForTest(Persona $persona): User
{
    return User::query()->where('email', $persona->email())->sole();
}

function integrationOrderOfForTest(Registration $registration): ?Order
{
    $orderId = OrderLine::query()->where('settles_kind', 'registration')->where('settles_ref', $registration->getKey())->value('order_id');

    return $orderId === null ? null : Order::query()->find($orderId);
}

/**
 * Whether the person works an accepted shift at the event right now, in a
 * team of that name if one is given.
 */
function integrationOnDutyForTest(Event $event, User $person, ?string $team = null): bool
{
    $now = CarbonImmutable::now();

    return Assignment::query()
        ->join('shifts', 'shifts.id', '=', 'assignments.shift_id')
        ->join('teams', 'teams.id', '=', 'shifts.team_id')
        ->where('shifts.event_id', $event->getKey())
        ->where('assignments.user_id', $person->getKey())
        ->where('assignments.state', AssignmentState::Accepted->value)
        ->where('shifts.starts_at', '<=', $now)
        ->where('shifts.ends_at', '>', $now)
        ->when($team !== null, fn ($query) => $query->where('teams.name', $team))
        ->exists();
}

it('runs every slice without leaving a prerequisite out', function () {
    $output = showcaseSeedOutputForTest();

    expect($output)->toContain('Phase aftermath: 7 event(s).')
        ->and(showcaseSkipNotesForTest($output))->toBe([]);
});

it('sells Ben his 10er Reihe on both editions: six holders, two open invitations, Bens Clan on its row, seats picked', function (ShowcaseStage $stage, string $row) {
    $event = integrationEventForTest($stage);
    $ben = integrationPersonaForTest(Persona::Ben);
    $registration = Registration::query()->where('event_id', $event->getKey())->where('registrant_user_id', $ben->getKey())->with('registrationType')->sole();
    $tickets = Admission::query()->where('registration_id', $registration->getKey())->get();
    $invitations = AdmissionClaimLink::query()->whereIn('admission_id', $tickets->modelKeys())->whereNull('claimed_at')->whereNull('revoked_at')->count();
    $claim = ResourceClaim::query()->where('registration_id', $registration->getKey())->whereNotNull('seat_row_id')->sole();
    $picked = ResourceBooking::query()->where('claim_id', $claim->getKey())->whereIn('state', BookingState::occupyingValues())->whereNotNull('admission_id')->count();

    expect($registration->registrationType->name)->toBe('10er Reihe')
        ->and(integrationOrderOfForTest($registration)?->status)->toBe(OrderStatus::Paid)
        ->and($tickets)->toHaveCount(10)
        ->and($tickets->whereNotNull('holder_user_id'))->toHaveCount(6)
        ->and($tickets->pluck('holder_user_id')->contains($ben->getKey()))->toBeTrue()
        ->and($invitations)->toBe(2)
        ->and(SeatRow::query()->whereKey($claim->seat_row_id)->value('label'))->toBe($row)
        ->and($claim->group_name)->toBe('Bens Clan')
        ->and($claim->state)->toBe(ClaimState::Placed)
        // Ben and three of his holders picked their seats in the row.
        ->and($picked)->toBe(4);
})->with([
    'Vorverkauf' => [ShowcaseStage::Presale, 'Reihe B1'],
    'Live' => [ShowcaseStage::Live, 'Reihe C1'],
]);

it('gives Anna and David their own paid seat ticket on both editions, held and seated', function (ShowcaseStage $stage) {
    $event = integrationEventForTest($stage);

    foreach ([Persona::Anna, Persona::David] as $persona) {
        $person = integrationPersonaForTest($persona);
        $registration = Registration::query()->where('event_id', $event->getKey())->where('registrant_user_id', $person->getKey())->with('registrationType')->sole();
        $claim = ResourceClaim::query()->where('registration_id', $registration->getKey())->sole();

        expect($registration->registrationType->name)->toBe('Sitzplatz', $persona->value)
            ->and(integrationOrderOfForTest($registration)?->status)->toBe(OrderStatus::Paid)
            ->and(Admission::query()->where('registration_id', $registration->getKey())->sole()->holder_user_id)->toBe($person->getKey())
            ->and($claim->state)->toBe(ClaimState::Placed, $persona->value);
    }
})->with([
    'Vorverkauf' => [ShowcaseStage::Presale],
    'Live' => [ShowcaseStage::Live],
]);

it('plays the live CS2 cup with eight complete teams, Team David waiting for his report, and has David pre-signed at the presale', function () {
    $live = integrationEventForTest(ShowcaseStage::Live);
    $david = integrationPersonaForTest(Persona::David);
    $cup = Competition::query()->where('event_id', $live->getKey())->where('slug', ShowcaseCompetitions::CS2_CUP_SLUG)->sole();
    $field = Entrant::query()->where('competition_id', $cup->getKey())->where('state', EntrantState::CheckedIn)->get();
    $teams = CompetitionTeam::query()->whereIn('id', $field->pluck('competition_team_id'))->get();
    $teamDavid = $teams->firstWhere('name', ShowcaseEntries::TEAM_DAVID);
    $davids = $field->firstWhere('competition_team_id', $teamDavid?->getKey());

    expect($cup->status)->toBe(CompetitionStatus::Running)
        ->and($field)->toHaveCount(8)
        ->and($teams->every(fn (CompetitionTeam $team): bool => count($team->memberUserIds()) === 5))->toBeTrue()
        ->and($teamDavid?->isCaptain($david->getKey()))->toBeTrue();

    // His quarter-final: the other side has reported, his report is missing.
    $match = CompetitionMatch::query()->where('competition_id', $cup->getKey())->where('round', 1)->get()
        ->first(fn (CompetitionMatch $match): bool => $match->slots()->where('entrant_id', $davids->getKey())->exists());
    $reports = MatchResultReport::query()->where('competition_match_id', $match->getKey())->get();

    expect($match->state)->toBe(MatchState::Scheduled)
        ->and($reports)->toHaveCount(1)
        ->and($reports->first()->entrant_id)->not->toBe($davids->getKey());

    // The live Rocket League groups are drawn for eight teams of two.
    $rocketLeague = Competition::query()->where('event_id', $live->getKey())->where('slug', ShowcaseCompetitions::ROCKET_LEAGUE_SLUG)->sole();

    expect($rocketLeague->status)->toBe(CompetitionStatus::Running)
        ->and(CompetitionMatch::query()->where('competition_id', $rocketLeague->getKey())->where('state', MatchState::Finished)->count())->toBeGreaterThan(0);

    // The Mario Kart championship on the tickets Ticketing sells: a qualifier and a final, entries from those holders.
    $marioKart = Competition::query()->where('event_id', $live->getKey())->where('slug', ShowcaseCompetitions::MARIO_KART_SLUG)->sole();
    $marioKartEntrants = Entrant::query()->where('competition_id', $marioKart->getKey())->get();

    expect($marioKart->status)->toBe(CompetitionStatus::Running)
        ->and(Stage::query()->where('competition_id', $marioKart->getKey())->count())->toBe(2)
        ->and($marioKartEntrants)->toHaveCount(ShowcasePlay::MARIO_KART_FIELD)
        ->and($marioKartEntrants->every(fn (Entrant $entrant): bool => $entrant->state === EntrantState::CheckedIn))->toBeTrue()
        ->and(ScoreEntry::query()->whereIn('entrant_id', $marioKartEntrants->pluck('id'))->count())->toBe(24 * 3 + 19);

    // Pre-signed at the presale, on his own ticket.
    $presale = integrationEventForTest(ShowcaseStage::Presale);
    $presaleCup = Competition::query()->where('event_id', $presale->getKey())->where('slug', ShowcaseCompetitions::CS2_CUP_SLUG)->sole();
    $presaleTeam = CompetitionTeam::query()->where('event_id', $presale->getKey())->where('name', ShowcaseEntries::TEAM_DAVID)->sole();

    expect(Entrant::query()->where('competition_id', $presaleCup->getKey())->where('competition_team_id', $presaleTeam->getKey())->sole()->state)->toBe(EntrantState::Registered)
        ->and($presaleTeam->isCaptain($david->getKey()))->toBeTrue();
});

it('has Hanna scanning at the door on an Einlass shift and Clara on duty at the live edition', function () {
    $live = integrationEventForTest(ShowcaseStage::Live);
    $hanna = integrationPersonaForTest(Persona::Hanna);
    $scans = CheckIn::query()
        ->whereIn('checkpoint_id', Checkpoint::query()->where('event_id', $live->getKey())->select('id'))
        ->where('operator_user_id', $hanna->getKey())
        ->where('result', CheckInResult::Accepted)
        ->count();

    expect($scans)->toBeGreaterThan(10)
        ->and(integrationOnDutyForTest($live, $hanna, 'Einlass'))->toBeTrue()
        ->and(integrationOnDutyForTest($live, integrationPersonaForTest(Persona::Clara)))->toBeTrue();
});

it('binds the doors to the Saalplan\'s stations', function (ShowcaseStage $stage, array $doors) {
    $event = integrationEventForTest($stage);
    $stations = Checkpoint::query()->where('event_id', $event->getKey())->where('kind', CheckpointKind::Door->value)->whereNotNull('station_id')->get()
        ->mapWithKeys(fn (Checkpoint $door): array => [$door->name => EventStation::query()->find($door->station_id)?->name])
        ->sortKeys()
        ->all();
    $plan = Plan::query()->where('event_id', $event->getKey())->where('name', 'Saalplan')->sole();

    expect($stations)->toBe($doors)
        ->and($plan->published_at)->not->toBeNull();
})->with([
    'Live' => [ShowcaseStage::Live, ['Abholung' => 'Abholung', 'Haupteingang' => 'Einlass', 'Infopoint' => 'Infopoint']],
    'Vorverkauf' => [ShowcaseStage::Presale, ['Abholung' => 'Abholung', 'Haupteingang' => 'Einlass']],
]);

it('shows the presale on the home page: capacity bar, ticket stats, competitions and sponsors', function () {
    $presale = integrationEventForTest(ShowcaseStage::Presale);
    $percent = app(EventCapacity::class)->forEvent((string) $presale->brand_id, (string) $presale->getKey())?->percentTaken();
    $blocks = collect(test()->get('http://demo.localhost/')->assertSuccessful()->viewData('page')['props']['blocks'])->keyBy('key');

    expect($percent)->toBeGreaterThanOrEqual(25)->toBeLessThanOrEqual(60)
        ->and($blocks['event-hero']['props']['capacityPercent'])->toBe($percent)
        ->and($blocks['ticket-stats']['props']['rows'])->not->toBeEmpty()
        ->and($blocks['competition-list']['props']['competitions'])->not->toBeEmpty()
        ->and($blocks['sponsors']['props']['sponsors'])->toHaveCount(Sponsor::query()->where('active', true)->count())
        ->and(Sponsor::query()->count())->toBe(4);
});

it('writes the seating page and the menu once the presale plan is published, and the tournaments page with every competition block', function () {
    $presale = integrationEventForTest(ShowcaseStage::Presale);
    $plan = Plan::query()->where('event_id', $presale->getKey())->where('name', 'Saalplan')->sole();
    $pages = StaticPage::query()->get()->keyBy('slug');
    $seatplan = collect($pages['seating']->blocks?->toArray())->firstWhere('type', 'public-seatplan');
    $tournaments = collect($pages['tournaments']->blocks?->toArray())->pluck('type')->all();

    expect($pages->keys()->sort()->values()->all())->toBe(['about', 'home', 'seating', 'tournaments'])
        ->and($seatplan['data']['planId'] ?? null)->toBe($plan->getKey())
        ->and($tournaments)->toBe(['text', 'competition-list', 'competition-list', 'competition-list', 'competition-widget', 'competition-signup-countdown', 'competition-prizes'])
        ->and(BrandMenuItem::query()->count())->toBe(3);

    $home = test()->get('http://demo.localhost/')->assertSuccessful();

    expect(collect($home->viewData('page')['props']['brandMenu'])->pluck('label')->all())->toBe(['Turniere', 'Sitzplan', 'Hilfe']);

    test()->get('http://demo.localhost/pages/seating')->assertSuccessful();
    test()->get('http://demo.localhost/pages/tournaments')->assertSuccessful();
});

it('files support requests about what really happened on the live edition and the presale, none left unseen', function () {
    $live = integrationEventForTest(ShowcaseStage::Live);
    $presale = integrationEventForTest(ShowcaseStage::Presale);
    $requests = SupportRequest::query()->get();

    expect($requests->where('state', SupportRequestState::Received))->toHaveCount(0)
        ->and($requests->filter(fn (SupportRequest $request): bool => $request->context->event === $live->slug)->count())->toBeGreaterThanOrEqual(5);

    // Everybody who writes about an edition holds a ticket or an order there.
    foreach ($requests->whereNotNull('user_id') as $request) {
        $event = match ($request->context->event) {
            $live->slug => $live,
            $presale->slug => $presale,
            default => null,
        };

        if ($event === null) {
            continue;
        }

        expect(Admission::query()->where('event_id', $event->getKey())->where('holder_user_id', $request->user_id)->exists()
            || Order::query()->where('event_id', $event->getKey())->where('payer_user_id', $request->user_id)->exists())->toBeTrue($request->message);
    }

    // The seat problem names the reporter's own seat.
    $seat = $requests->first(fn (SupportRequest $request): bool => str_starts_with($request->message, 'Mein Sitzplatz'));
    $tickets = Admission::query()->where('event_id', $live->getKey())->where('holder_user_id', $seat->user_id)->pluck('id');
    $ref = Resource::query()->whereKey(ResourceBooking::query()->whereIn('admission_id', $tickets)->whereIn('state', BookingState::occupyingValues())->value('resource_id'))->value('ref');

    expect($ref)->not->toBeNull()
        ->and($seat->message)->toContain("Mein Sitzplatz {$ref} ");

    // Emil's transfer was ordered before he asked about it; the second
    // transfer's buyer is the one whose order was refunded.
    $emil = integrationPersonaForTest(Persona::Emil);
    $emilsRequest = $requests->firstWhere('user_id', $emil->getKey());
    $paidTwice = $requests->first(fn (SupportRequest $request): bool => str_contains($request->message, 'zweimal überwiesen'));

    expect(Order::query()->where('event_id', $presale->getKey())->where('payer_user_id', $emil->getKey())->where('status', OrderStatus::Pending)->where('created_at', '<', $emilsRequest->created_at)->exists())->toBeTrue()
        ->and(Order::query()->where('event_id', $presale->getKey())->where('payer_user_id', $paidTwice->user_id)->where('status', OrderStatus::Refunded)->exists())->toBeTrue();
});

it('refunds the cancelled Turniertag, all but one order', function () {
    $cancelled = integrationEventForTest(ShowcaseStage::Cancelled);
    $orders = Order::query()->where('event_id', $cancelled->getKey())->get();
    $refunded = $orders->where('status', OrderStatus::Refunded);

    expect($cancelled->state)->toBe(EventLifecycleState::Cancelled)
        ->and($orders)->toHaveCount(12)
        ->and($refunded)->toHaveCount(11)
        ->and(CreditNote::query()->whereIn('order_id', $refunded->modelKeys())->count())->toBe(11)
        ->and($orders->where('status', OrderStatus::Paid))->toHaveCount(1);
});

it('locks the tickets and seats of the closed editions', function (ShowcaseStage $stage) {
    $event = integrationEventForTest($stage);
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

    expect(fn () => app(ActionDispatcher::class)->as(Actor::system('admission:test'))
        ->dispatch(UnassignHolder::class, $ticket, UnassignHolder::ACTOR_MANAGER, $buyer->getKey(), UnassignHolder::REASON_MANAGER))
        ->toThrow(EventClosedException::class)
        ->and(ClosedEventSeats::isClosed((string) $event->brand_id, (string) $event->getKey()))->toBeTrue()
        ->and(ResourceBooking::query()->whereIn('claim_id', ResourceClaim::query()->where('event_id', $event->getKey())->select('id'))->where('state', BookingState::Confirmed->value)->exists())->toBeTrue();
})->with([
    'Rückblick' => [ShowcaseStage::Concluded],
    'Archiv' => [ShowcaseStage::Archived],
]);

it('renders the seeded invoices and credit notes with the real renderers', function () {
    $emil = integrationPersonaForTest(Persona::Emil);
    $presale = integrationEventForTest(ShowcaseStage::Presale);
    $cancelled = integrationEventForTest(ShowcaseStage::Cancelled);
    $invoices = collect([
        // Emil's dunned Rechnung, a sponsor's invoice and a seat paid by transfer.
        Invoice::query()->whereIn('order_id', Order::query()->where('event_id', $presale->getKey())->where('payer_user_id', $emil->getKey())->select('id'))->first(),
        Invoice::query()->where('order_id', integrationOrderOfForTest(Registration::query()->where('event_id', $presale->getKey())->where('organization_name', 'Hexatech GmbH')->sole())?->getKey())->first(),
        Invoice::query()->whereIn('order_id', Order::query()->where('event_id', integrationEventForTest(ShowcaseStage::Live)->getKey())->where('status', OrderStatus::Paid)->select('id'))->first(),
    ])->filter();
    $creditNote = CreditNote::query()->whereIn('order_id', Order::query()->where('event_id', $cancelled->getKey())->select('id'))->first();

    expect($invoices)->toHaveCount(3)
        ->and($creditNote)->not->toBeNull();

    foreach ($invoices as $invoice) {
        expect(app(InvoiceDocumentRenderer::class)->render($invoice))->toStartWith('%PDF');
    }

    expect(app(CreditNoteDocumentRenderer::class)->render($creditNote))->toStartWith('%PDF');
});

it('leaves every row it does not own as it found it, with every slice at work', function () {
    $before = showcaseForeignSnapshotForTest();
    $after = showcaseTableSnapshotForTest();
    $foreignBrands = Brand::query()->whereKeyNot(showcaseBrandForTest()->getKey())->pluck('id')->all();

    expect($before)->not->toBeEmpty()
        ->and($foreignBrands)->toHaveCount(2);

    foreach ($before as $table => $rows) {
        expect(array_values(array_diff($rows, $after[$table] ?? [])))->toBe([], "{$table}: rows changed or removed");

        if (Schema::hasColumn($table, 'brand_id')) {
            $added = array_diff($after[$table] ?? [], $rows);
            $foreign = array_filter($added, fn (string $row): bool => in_array(json_decode($row, true)['brand_id'] ?? null, $foreignBrands, true));

            expect(array_values($foreign))->toBe([], "{$table}: rows added for another brand");
        }
    }

    $addedUsers = array_diff($after['users'], $before['users']);

    expect(collect($addedUsers)->map(fn (string $row): string => json_decode($row, true)['email'])->reject(fn (string $email): bool => str_ends_with($email, '@'.Persona::EMAIL_DOMAIN))->all())->toBe([]);
});

it('writes nothing on a second run', function () {
    $counts = showcaseRowCountsForTest();

    [$exitCode, $output] = runShowcaseSeedForTest();

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('Nothing to do')
        ->and(showcaseSkipNotesForTest($output))->toBe([])
        ->and(showcaseRowCountsForTest())->toBe($counts);
});

it('rolls an ended live edition over and seeds the next one with every slice', function () {
    $previous = integrationEventForTest(ShowcaseStage::Live);

    $this->travel(4)->days();

    [$exitCode, $output] = runShowcaseSeedForTest();

    app(BrandContext::class)->set(showcaseBrandForTest());

    $next = integrationEventForTest(ShowcaseStage::Live);
    $ben = integrationPersonaForTest(Persona::Ben);
    $bensClaim = ResourceClaim::query()->where('event_id', $next->getKey())->where('registrant_user_id', $ben->getKey())->whereNotNull('seat_row_id')->sole();
    $cup = Competition::query()->where('event_id', $next->getKey())->where('slug', ShowcaseCompetitions::CS2_CUP_SLUG)->sole();

    expect($exitCode)->toBe(0)
        ->and(showcaseSkipNotesForTest($output))->toBe([])
        ->and($next->getKey())->not->toBe($previous->getKey())
        ->and($next->state)->toBe(EventLifecycleState::Running)
        ->and($previous->refresh()->state)->toBe(EventLifecycleState::Concluded)
        // Every slice seeded the new edition.
        ->and(Plan::query()->where('event_id', $next->getKey())->where('name', 'Saalplan')->whereNotNull('published_at')->exists())->toBeTrue()
        ->and(Admission::query()->where('event_id', $next->getKey())->count())->toBeGreaterThanOrEqual(90)
        ->and(SeatRow::query()->whereKey($bensClaim->seat_row_id)->value('label'))->toBe('Reihe C1')
        ->and($bensClaim->group_name)->toBe('Bens Clan')
        ->and(CheckIn::query()->whereIn('checkpoint_id', Checkpoint::query()->where('event_id', $next->getKey())->select('id'))->where('result', CheckInResult::Accepted)->count())->toBeGreaterThan(50)
        ->and(Entrant::query()->where('competition_id', $cup->getKey())->where('state', EntrantState::CheckedIn)->count())->toBe(8)
        ->and(integrationOnDutyForTest($next, integrationPersonaForTest(Persona::Clara)))->toBeTrue()
        ->and(SupportRequest::query()->get()->filter(fn (SupportRequest $request): bool => $request->context->event === $next->slug)->count())->toBeGreaterThanOrEqual(5)
        ->and(SupportRequest::query()->where('state', SupportRequestState::Received)->count())->toBe(0)
        // The ended edition gave its game servers back; its tournaments
        // stay as the event left them.
        ->and(MatchSession::query()->where('event_id', $previous->getKey())->whereNotIn('state', [MatchSessionState::Cancelled, MatchSessionState::Ended])->exists())->toBeFalse()
        ->and(MatchSession::query()->where('event_id', $next->getKey())->where('state', MatchSessionState::Live)->count())->toBe(1);
});
