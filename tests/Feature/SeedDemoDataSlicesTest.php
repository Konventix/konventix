<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\BadgeTemplate;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\ParticipantProfile;
use Konventix\Competition\Models\Standing;
use Konventix\Compliance\Enums\PolicyVersionState;
use Konventix\Compliance\Models\Consent;
use Konventix\Compliance\Models\DataSubjectRequest;
use Konventix\Compliance\Models\DataSubjectRequestResponse;
use Konventix\Compliance\Models\Policy;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Compliance\Models\RetentionRule;
use Konventix\Content\Enums\ContentType;
use Konventix\Content\Enums\PublicationState;
use Konventix\Content\Models\Author;
use Konventix\Content\Models\ContentEntry;
use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Models\BrandMailSettings;
use Konventix\Messaging\Models\InboxNotification;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Messaging\Models\Recipient;
use Konventix\Messaging\Models\Suppression;
use Konventix\Platform\Blocks\BlockCompositionRenderer;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Media\MediaAccess;
use Konventix\Platform\Models\AdminFavorite;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\FooterColumn;
use Konventix\Platform\Models\FooterLink;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Models\MediaUsage;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Models\StaticPage;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Models\InvitationToken;
use Konventix\Registration\Models\Registrant;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Models\WaitlistEntry;
use Konventix\Resources\Blocks\PublicSeatplanBlock;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\Resource;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceCompetition;
use Konventix\Resources\Models\ResourceCompetitionEntrant;
use Konventix\Resources\Models\SeatRow;
use Konventix\Resources\Support\PublicSeatplanReader;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\Shift;
use Konventix\Staffing\Models\Team;
use Laravel\Pennant\Feature;

/*
 * The demo seed's lighter slices, asserted per module. Split from
 * SeedDemoDataCommandTest for the reason given there (#262).
 *
 * One seed for the whole file (#585): every test here reads the same
 * single-brand, one-event, twelve-registration instance, which the file's
 * first test seeds and the rest start from (`seedDemoDataOncePerFileForTest()`,
 * `Tests\SharedSeed`); each test's own writes, the media slice's re-run
 * included, still roll back with it. Twelve is what the registration and
 * tournament slices need (the Late bird quota must run out, Competition needs
 * eight eligible players); the other slices assert nothing that depends on
 * the count. Seven separate seeds made this file the second-slowest of the
 * suite. The tests that need a run of their own, or none, are in
 * SeedDemoDataOwnRunTest.
 */
// The seed writes real files through StoreMediaUpload; without a fake disk
// every run of this suite litters the configured media storage. Faked by the
// deployment's configured name rather than 'media' literally: a checkout that
// points MEDIA_DISK at S3 must still be tested against the disk uploads
// actually land on.
beforeEach(function (): void {
    Storage::fake(mediaDiskNameForTest());

    seedDemoDataOncePerFileForTest($this, registrations: 12);
});

/**
 * The registration catalogue is deliberately messy: a screen full of
 * uniformly confirmed rows demonstrates nothing.
 */
it('seeds registration states, waitlists and invitation tokens', function () {
    $brand = seededDemoBrandForTest();
    $live = seededDemoEventsForTest($brand)->firstWhere('state', EventLifecycleState::Running);

    $types = RegistrationType::withoutBrandScope()
        ->where('event_id', $live->getKey())
        ->pluck('name');

    // SXLan seeds as the LAN archetype: players and sponsors, not visitors
    // and exhibitors. The machinery behind them is the same either way.
    expect($types)->toContain('Player', 'Crew', 'Sponsor', 'Late bird', 'Supporter');

    $registrations = Registration::withoutBrandScope()->where('event_id', $live->getKey())->get();

    expect($registrations->where('status', RegistrationStatus::Confirmed))->not->toBeEmpty()
        // The approval queue: submitted applications waiting on a decision.
        ->and($registrations->where('status', RegistrationStatus::Submitted))->not->toBeEmpty()
        ->and($registrations->where('status', RegistrationStatus::Rejected))->toHaveCount(1)
        ->and($registrations->where('status', RegistrationStatus::Cancelled))->not->toBeEmpty();

    // The Late bird quota runs out, so the overflow queues and the head of
    // the queue is offered the spot a cancellation released.
    $waitlist = WaitlistEntry::withoutBrandScope()->where('event_id', $live->getKey())->get();
    expect($waitlist)->not->toBeEmpty();

    // Invite-only means invite-only: both tokens exist and the single-use one
    // has been spent.
    $tokens = InvitationToken::withoutBrandScope()->where('brand_id', $brand->getKey())->get();
    expect($tokens)->toHaveCount(2)
        ->and($tokens->firstWhere('max_uses', 1)->uses)->toBe(1);
});

/**
 * The public seat plan block (D-RES-07) has a page to be seen on: the LAN's
 * first event publishes a plan with its pickup point, and `/pages/seating`
 * holds the block pointing at it — which resolves only because the demo event
 * is listed in Resources' own projection of Event's listing state.
 */
it('seeds a page with the public seat plan block for the LAN\'s published plan', function () {
    $brand = seededDemoBrandForTest();

    $page = StaticPage::withoutBrandScope()->where('brand_id', $brand->getKey())->where('slug', 'seating')->firstOrFail();
    $block = $page->blocks->toArray()[0];
    $plan = Plan::withoutBrandScope()->where('brand_id', $brand->getKey())->whereNotNull('published_at')->firstOrFail();

    expect($block['type'])->toBe('public-seatplan')
        ->and($block['data']['planId'])->toBe($plan->getKey())
        ->and($block['data']['eventId'])->toBe($plan->event_id);

    $props = app(BrandContext::class)->withBrand($brand, fn (): array => (new PublicSeatplanBlock)->resolve($block['data']));

    expect($props['found'])->toBeTrue()
        ->and($props['planName'])->toBe($plan->name);
});

/**
 * The gated modules (ADR-0003). Their data exists only because the features
 * were switched on before the registrations that feed them ran.
 */
it('seeds resources, staffing and a played tournament', function () {
    $brand = seededDemoBrandForTest();
    $live = seededDemoEventsForTest($brand)->firstWhere('state', EventLifecycleState::Running);

    // The LAN catalogue: a 24-seat grid, four sponsor booths and one
    // quantity-mode locker bank — both capacity modes, seats booked through
    // the real hold/confirm pair — plus the eight places of the plan's demo
    // row (#612).
    expect(Resource::withoutBrandScope()->where('brand_id', $brand->getKey())->count())->toBe(37);

    // The demo row ticket (#612, ADR-0090): "Clan row" took "Reihe 1" whole
    // at its checkout, every place confirmed, its quota counting the seats.
    $row = SeatRow::withoutBrandScope()->where('brand_id', $brand->getKey())->where('event_id', $live->getKey())->sole();
    $rowClaim = ResourceClaim::withoutBrandScope()->where('seat_row_id', $row->id)->sole();
    expect($row->label)->toBe('Reihe 1')
        ->and($row->seat_count)->toBe(8)
        ->and($rowClaim->state)->toBe(ClaimState::Placed)
        // The clan named its row (#615, D-RES-14).
        ->and($rowClaim->group_name)->toBe('Demo Clan')
        ->and(ResourceBooking::withoutBrandScope()->where('claim_id', $rowClaim->id)->where('state', BookingState::Confirmed->value)->count())->toBe(8)
        ->and(Registration::withoutBrandScope()->findOrFail($rowClaim->registration_id)->quotaUnits())->toBe(8);

    // The seat card (D-RES-16, ADR-0093) has somebody to name: the clan's buyer
    // holds a ticket of the row ticket, agreed to be shown on the plan, and
    // picked the row's first seat — so the public plan carries one handle, on
    // that seat, where the event shows names.
    $captain = User::query()->findOrFail($rowClaim->registrant_user_id);
    $picked = ResourceBooking::withoutBrandScope()->where('claim_id', $rowClaim->id)->whereNotNull('admission_id')->get();
    $firstSeat = Resource::withoutBrandScope()->where('seat_row_id', $row->id)->orderBy('seat_row_position')->firstOrFail();
    expect($captain->show_seat_publicly)->toBeTrue()
        ->and($picked)->toHaveCount(1)
        ->and($picked->first()->resource_id)->toBe($firstSeat->getKey())
        ->and(Admission::withoutBrandScope()->whereKey($picked->first()->admission_id)->value('holder_user_id'))->toBe($captain->getKey());

    $plan = Plan::withoutBrandScope()->where('event_id', $live->getKey())->firstOrFail();
    $occupancy = app(BrandContext::class)->withBrand($brand, fn (): ?array => app(PublicSeatplanReader::class)->occupancyBody($live->getKey(), $plan->getKey()));

    expect($occupancy)->not->toBeNull();

    $answer = json_decode($occupancy['body'], true);
    expect($answer['namesEnabled'])->toBeTrue()
        ->and($answer['names'])->toBe([$firstSeat->getKey() => ['username' => $captain->username, 'profileUrl' => null]])
        ->and($answer['rowBlocks'][0]['rowLabel'])->toBe('Reihe 1')
        ->and($answer['rowBlocks'][0]['groupName'])->toBe('Demo Clan');

    $bookings = ResourceBooking::withoutBrandScope()->where('brand_id', $brand->getKey())->get();
    expect($bookings)->not->toBeEmpty()
        // The sponsor's booth came from a resource_claim grant, not from here.
        ->and($bookings->whereNotNull('registration_id'))->not->toBeEmpty();

    // Two teams, three shifts, and people signed up for them.
    expect(Team::withoutBrandScope()->where('event_id', $live->getKey())->count())->toBe(2)
        ->and(Shift::withoutBrandScope()->where('event_id', $live->getKey())->count())->toBe(3)
        ->and(Assignment::withoutBrandScope()->where('brand_id', $brand->getKey())->count())->toBeGreaterThan(0);

    // Four brackets of the same eight-team field (board design §11, seeded
    // by `DemoCompetitionSeeder::seedBoard()`): the Main Cup played to the
    // final (7 matches), the Side Bracket drawn with round one on the clock,
    // a Group Cup with group A played out, and a Double Trouble bracket
    // drawn but untouched.
    expect(Entrant::withoutBrandScope()->where('brand_id', $brand->getKey())->count())->toBe(32);

    $matches = CompetitionMatch::withoutBrandScope()->where('brand_id', $brand->getKey())->get();
    expect($matches->where('state', MatchState::Finished))->toHaveCount(13)
        ->and($matches->where('state', MatchState::Scheduled))->toHaveCount(4)
        ->and($matches->where('state', MatchState::Pending))->toHaveCount(24)
        // Standings exist only because the Main Cup final was decided: in
        // single elimination you finish where you were knocked out, and
        // nothing else seeded here reaches a decided state.
        ->and(Standing::withoutBrandScope()->where('brand_id', $brand->getKey())->count())->toBe(8);

    // F3d: Resources' copy of the field, for the plan view's team and status
    // overlays — every entry, named, under a competition it knows.
    $copies = ResourceCompetitionEntrant::withoutBrandScope()->where('brand_id', $brand->getKey())->get();
    expect($copies)->toHaveCount(32)
        ->and($copies->whereNull('team_name'))->toBeEmpty()
        ->and(ResourceCompetition::withoutBrandScope()->whereIn('id', $copies->pluck('competition_id')->unique())->whereNotNull('name')->count())->toBe(4);
});

/**
 * The page-builder blocks Competition registers (D-CMP-46) are proven end to
 * end by a page the tournament slice seeds: it names the live event and its
 * competitions by ULID, so it exists only after they do. Rendered the way a
 * visitor's request renders it, through the block pipeline under the brand.
 */
it('seeds a tournaments page whose four Competition blocks render', function () {
    $brand = seededDemoBrandForTest();
    $live = seededDemoEventsForTest($brand)->firstWhere('state', EventLifecycleState::Running);
    $page = StaticPage::withoutBrandScope()->where('brand_id', $brand->getKey())->firstWhere('slug', 'tournaments');

    expect($page)->not->toBeNull();

    $rendered = app(BrandContext::class)->withBrand($brand, fn (): array => app(BlockCompositionRenderer::class)->renderCached(
        $brand->getKey(),
        $page->blocks->toArray(),
    ));

    expect(array_column($rendered, 'key'))->toBe(['competition-list', 'competition-signup-countdown', 'competition-widget', 'competition-participants']);

    [$list, $countdown, $widget, $participants] = array_column($rendered, 'props');

    // The event's competitions, the Time Trial still open for entries; the
    // Main Cup was played out and signup closed long ago.
    expect($list['found'])->toBeTrue()
        ->and($list['eventName'])->toBe($live->name)
        ->and(array_column($list['competitions'], 'name'))->toContain('Main Cup', 'Time Trial')
        ->and(collect($list['competitions'])->firstWhere('name', 'Time Trial')['state'])->toBe('open')
        ->and(collect($list['competitions'])->firstWhere('name', 'Main Cup')['state'])->toBe('running')
        ->and($countdown['competition'])->toMatchArray(['name' => 'Time Trial', 'state' => 'open'])
        ->and($countdown['competition']['signupClosesAt'])->not->toBeNull()
        ->and($widget['competition'])->toMatchArray(['name' => 'Time Trial', 'state' => 'open'])
        // The eight teams of the played Main Cup, listed by the block.
        ->and($participants)->toMatchArray(['found' => true, 'heading' => 'Main Cup field', 'entrants' => 8, 'more' => 0])
        ->and($participants['teams'])->toHaveCount(8);

    // Players are handles (ADR-0065, D-CMP-50), never the real names the
    // roster rows are projected from. The one exception is a person the
    // compliance slice anonymized — its fulfilled deletion request is drawn
    // from the registrants at random, so it can be in the field, and then
    // anywhere in the list: a tombstone has no handle and prints as a neutral
    // "Player" (`username` null). So the assertion is the rule, not one
    // position: everybody listed with a handle has the handle their profile
    // carries, nobody without one is a live profile, and no real name is in
    // the props.
    $mainCup = Competition::withoutBrandScope()->where('brand_id', $brand->getKey())->where('name', 'Main Cup')->firstOrFail();
    $teamIds = Entrant::withoutBrandScope()->where('competition_id', $mainCup->getKey())->pluck('competition_team_id');
    $userIds = CompetitionTeamMember::withoutBrandScope()->whereIn('competition_team_id', $teamIds)->pluck('user_id');
    $profiles = ParticipantProfile::query()->whereIn('user_id', $userIds)->get();
    $erased = $profiles->whereNotNull('anonymized_at');
    $members = collect($participants['teams'])->flatMap(static fn (array $team): array => $team['members']);

    expect($userIds)->not->toBeEmpty()
        ->and($members)->toHaveCount($userIds->count())
        ->and($members->pluck('username')->filter()->sort()->values()->all())
        ->toBe($profiles->whereNull('anonymized_at')->pluck('username')->filter()->sort()->values()->all())
        ->and($members->whereNull('username'))->toHaveCount($erased->count())
        ->and($members->every(static fn (array $member): bool => array_keys($member) === ['username', 'profileUrl']))->toBeTrue();

    $json = json_encode($participants, JSON_THROW_ON_ERROR);

    foreach ($profiles->whereNull('anonymized_at') as $profile) {
        expect($json)->not->toContain($profile->display_name);
    }
});

/**
 * The media slice (ADR-0035): placeholder artwork goes through the real
 * StoreMediaUpload action, so the demo library has stored files with `thumb`
 * variants, and the entities that reference them — the home page hero and the
 * event's badge template — leave usage references behind, which is what makes
 * the console's delete guard demonstrable.
 */
it('seeds the media library with referenced and unreferenced files', function () {
    $brand = seededDemoBrandForTest();

    // The library only: the demo gallery's photos are media items too, but
    // gallery-owned (`public`/`protected`, ADR-0077) and never in the picker.
    $media = MediaItem::withoutBrandScope()
        ->where('brand_id', $brand->getKey())
        ->where('access', MediaAccess::Library)
        ->get()
        ->keyBy('original_filename');

    expect($media)->toHaveCount(5)
        ->and($media->keys()->all())->toContain('sxlan-logo.png', 'sxlan-hero.jpg', 'sxlan-badge-background.png');

    // Without the symlink the seeded URLs hit the local disk's signed
    // storage/{path} route and 403 instead of serving the image.
    expect(file_exists(public_path('storage')))->toBeTrue();

    // Uploaded through the real action: files land on the disk and the
    // thumbnail generator produced a variant for every oversized image.
    $media->each(function (MediaItem $item): void {
        Storage::disk($item->disk)->assertExists($item->path);
        expect($item->variants)->toHaveKey('thumb');
        Storage::disk($item->disk)->assertExists($item->variants['thumb']);
    });

    // The badge template references its assets by ULID, never a path.
    $template = BadgeTemplate::withoutBrandScope()
        ->where('brand_id', $brand->getKey())
        ->firstOrFail();
    expect($template->layout->logoMediaId)->toBe($media['sxlan-logo.png']->getKey())
        ->and($template->layout->backgroundMediaId)->toBe($media['sxlan-badge-background.png']->getKey());

    // The home page hero references the seeded image by ULID (ADR-0043),
    // never by a resolved URL.
    $home = StaticPage::withoutBrandScope()->where('brand_id', $brand->getKey())->firstWhere('slug', 'home');
    expect($home->blocks[0]->data['imageMediaId'])->toBe($media['sxlan-hero.jpg']->getKey());

    // Library usages only; the demo gallery's three photos carry their own.
    $usages = MediaUsage::withoutBrandScope()->where('brand_id', $brand->getKey())->where('module', '!=', 'gallery')->get();
    expect(MediaUsage::withoutBrandScope()->where('brand_id', $brand->getKey())->where('module', 'gallery')->count())->toBe(3)
        ->and($usages)->toHaveCount(4)
        ->and($usages->where('module', 'admission'))->toHaveCount(2)
        ->and($usages->firstWhere('module', 'platform')->entity_id)->toBe($home->getKey())
        // The LAN archetype runs Sponsoring, and its one seeded sponsor
        // wears the Hexatech logo, so the dry run has a referenced sponsor logo.
        ->and($usages->firstWhere('module', 'sponsoring')->media_item_id)->toBe($media['sponsor-hexatech.png']->getKey())
        // Northwind stays unreferenced, so the console has a deletable file
        // next to guarded ones.
        ->and($usages->pluck('media_item_id'))->not->toContain($media['sponsor-northwind.png']->getKey());

    // Re-running tops up rather than duplicating: media is idempotent per
    // filename, the badge template on the event's fallback row, the gallery
    // per brand (five library items and three gallery photos).
    seedDemoDataForTest($this, registrations: 12);

    expect(MediaItem::withoutBrandScope()->where('brand_id', $brand->getKey())->count())->toBe(8)
        ->and(BadgeTemplate::withoutBrandScope()->where('brand_id', $brand->getKey())->count())->toBe(1)
        ->and(MediaUsage::withoutBrandScope()->where('brand_id', $brand->getKey())->count())->toBe(7);
});

/**
 * The brand-level configuration a demo is useless without: design tokens,
 * per-brand module activation (ADR-0003), roles somebody actually holds, and
 * the operator console's own favorites.
 */
it('seeds brand theming, module activation, roles and favorites', function () {
    $brand = seededDemoBrandForTest();

    expect($brand->fresh()->theme_tokens)->toHaveKey('accent');

    // Modules with a domain behind them are switched on; the scaffolds stay
    // off, which is what makes the gate visible on the brand page.
    $gate = app(ModuleGate::class);
    expect(Feature::for($brand)->active($gate->featureName('competition')))->toBeTrue()
        ->and(Feature::for($brand)->active($gate->featureName('resources')))->toBeTrue()
        ->and(Feature::for($brand)->active($gate->featureName('staffing')))->toBeTrue()
        // On since 0.9.0, when Agenda stopped being a scaffold — a seeded
        // brand now has a programme editor and a public timetable.
        ->and(Feature::for($brand)->active($gate->featureName('agenda')))->toBeTrue()
        // On for the LAN since the event sponsors feature (0.14.0).
        ->and(Feature::for($brand)->active($gate->featureName('sponsoring')))->toBeTrue()
        // On for the LAN with a game and both connections (GameOps console).
        ->and(Feature::for($brand)->active($gate->featureName('game-ops')))->toBeTrue()
        // Still a scaffold, and the one that keeps the gate visible here.
        ->and(Feature::for($brand)->active($gate->featureName('newsletter')))->toBeFalse();

    $roles = Role::query()->where('brand_id', $brand->getKey())->get();
    expect($roles->pluck('name')->all())->toContain('Brand Admin', 'Registration Desk', 'Content Editor')
        // A role nobody holds tells the console only half the story.
        ->and($roles->firstWhere('name', 'Content Editor')->users()->count())->toBeGreaterThan(0);

    expect(AdminFavorite::query()->count())->toBe(3);

    // The operator's footer (ADR-0001) — seeded once, and idempotent on
    // re-run, like the favorites above.
    expect(FooterLink::query()->where('kind', 'dialog')->exists())->toBeTrue();

    // ... and its first column carries the instance version (D-PLT-18), once:
    // what the migration gives an existing instance, so the demo shows it.
    $versionBlocks = FooterColumn::query()->orderBy('position')->get()
        ->flatMap(fn (FooterColumn $column): array => array_map(
            fn (array $block): array => [$column->heading, $block['type']],
            $column->blocks?->toArray() ?? [],
        ))
        ->filter(fn (array $placed): bool => $placed[1] === 'instance-version');
    expect($versionBlocks->values()->all())->toBe([['Contact', 'instance-version']]);

    // Every account emits UserRegistered, which is the only thing that feeds
    // the three read models of people (ADR-0004).
    expect(Registrant::query()->count())->toBe(20)
        ->and(Recipient::query()->count())->toBe(20)
        ->and(Author::query()->count())->toBe(20);
});

/**
 * Content, Compliance and Messaging: the three modules whose screens were
 * empty before this slice existed.
 */
it('seeds content, compliance paperwork and messaging history', function () {
    $brand = seededDemoBrandForTest();

    $entries = ContentEntry::withoutBrandScope()->where('brand_id', $brand->getKey())->get();
    expect($entries)->toHaveCount(4)
        ->and($entries->where('state', PublicationState::Published))->toHaveCount(3)
        ->and($entries->where('state', PublicationState::Draft))->toHaveCount(1)
        ->and($entries->where('type', ContentType::Announcement))->toHaveCount(1);

    $comments = DB::table('interaction_comments')->where('brand_id', $brand->getKey())->where('module', 'content')->get();
    expect($comments)->toHaveCount(4)
        ->and($comments->where('state', 'removed'))->toHaveCount(1)
        ->and($comments->where('report_count', '>', 0))->toHaveCount(1);

    // The operator's own AGB, Widerrufsbelehrung and Datenschutzerklaerung,
    // seeded once for every brand rather than per brand (#76, #184): without
    // them the public checkouts render no consent control at all on a freshly
    // seeded instance, and the registration page's Art. 13 sentence links
    // nowhere.
    $operatorPolicies = Policy::withoutBrandScope()->whereNull('brand_id')->get();

    expect($operatorPolicies->pluck('slug')->sort()->values()->all())->toBe(['privacy', 'terms', 'withdrawal']);

    $operatorVersions = PolicyVersion::withoutBrandScope()
        ->whereIn('policy_id', $operatorPolicies->modelKeys())
        ->get();

    expect($operatorVersions)->toHaveCount(3)
        ->and($operatorVersions->where('state', PolicyVersionState::Published))->toHaveCount(3)
        // Nothing in the repository passes itself off as the operator's real
        // legal text — the real ones wait on #91.
        ->and($operatorVersions->every(fn (PolicyVersion $version): bool => str_contains($version->content, 'PLACEHOLDER')))->toBeTrue();

    // Three policies; the terms carry a superseded v1 next to the published
    // v2, which is what "what did this person agree to" needs.
    expect(Policy::withoutBrandScope()->where('brand_id', $brand->getKey())->count())->toBe(3);

    $termsVersions = PolicyVersion::withoutBrandScope()
        ->whereIn('policy_id', Policy::withoutBrandScope()
            ->where('brand_id', $brand->getKey())
            ->where('slug', 'terms')
            ->select('id'))
        ->get();

    expect($termsVersions)->toHaveCount(2)
        ->and($termsVersions->where('state', PolicyVersionState::Published))->toHaveCount(1)
        ->and($termsVersions->where('state', PolicyVersionState::Superseded))->toHaveCount(1);

    $consents = Consent::withoutBrandScope()->where('brand_id', $brand->getKey())->get();
    expect($consents)->not->toBeEmpty()
        ->and($consents->whereNotNull('withdrawn_at'))->toHaveCount(1);

    expect(RetentionRule::query()->where('brand_id', $brand->getKey())->count())->toBe(3)
        ->and(RetentionRule::query()->where('brand_id', $brand->getKey())->where('active', false)->count())->toBe(1);

    // Three subject requests, one already refused, each fanned out to every
    // registered module handler.
    $requests = DataSubjectRequest::query()->where('filed_on_brand_id', $brand->getKey())->get();
    expect($requests)->toHaveCount(3)
        ->and(DataSubjectRequestResponse::query()
            ->whereIn('data_subject_request_id', $requests->pluck('id'))
            ->count())->toBeGreaterThan(0);

    // Messaging: sender identity, a delivery log across statuses, the bell.
    // Counted with a floor rather than exactly: the twelve seeded log rows are
    // joined by whatever the urgent announcement's fan-out produced, and that
    // depends on the queue driver — inline on `sync`, deferred to a worker on
    // anything else.
    expect(BrandMailSettings::withoutBrandScope()->where('brand_id', $brand->getKey())->count())->toBe(1)
        ->and(MessageRecord::withoutBrandScope()->where('brand_id', $brand->getKey())->count())
        ->toBeGreaterThanOrEqual(12)
        ->and(InboxNotification::withoutBrandScope()->where('brand_id', $brand->getKey())->count())
        ->toBeGreaterThanOrEqual(6)
        ->and(Suppression::withoutBrandScope()->where('brand_id', $brand->getKey())->count())->toBe(2);
});
