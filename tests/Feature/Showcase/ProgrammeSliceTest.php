<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Database\Seeders\Demo\DemoPlatformSeeder;
use Database\Seeders\Demo\Showcase\Persona;
use Database\Seeders\Demo\Showcase\Programme\ShowcaseAgenda;
use Database\Seeders\Demo\Showcase\Programme\ShowcaseCommunity;
use Database\Seeders\Demo\Showcase\Programme\ShowcasePages;
use Database\Seeders\Demo\Showcase\ShowcaseClock;
use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcasePeopleSeeder;
use Database\Seeders\Demo\Showcase\ShowcaseSeeder;
use Database\Seeders\Demo\Showcase\ShowcaseStage;
use Database\Seeders\Demo\Showcase\Slices\ShowcaseProgrammeSlice;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Konventix\Agenda\Models\AgendaItem;
use Konventix\Agenda\Models\CompetitionEntry;
use Konventix\Agenda\Models\Location;
use Konventix\Agenda\Models\Track;
use Konventix\Agenda\Programme\NowNext;
use Konventix\Community\Models\CommunityMember;
use Konventix\Community\Models\CommunityProfile;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Community\Models\RoomMute;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Enums\TeamRole;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\MatchSlot;
use Konventix\Content\Enums\Audience;
use Konventix\Content\Enums\ContentType;
use Konventix\Content\Enums\NotificationAudience;
use Konventix\Content\Enums\PublicationState;
use Konventix\Content\Enums\Urgency;
use Konventix\Content\Models\ContentEntry;
use Konventix\Event\Models\Event;
use Konventix\Event\Models\Venue;
use Konventix\Faq\Models\FaqCategory;
use Konventix\Faq\Models\FaqEntry;
use Konventix\Gallery\Enums\GalleryState;
use Konventix\Gallery\Enums\GalleryVisibility;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Enums\BrandMenuItemKind;
use Konventix\Platform\Enums\CommentMode;
use Konventix\Platform\Enums\CommentState;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\BrandMenuItem;
use Konventix\Platform\Models\InteractionComment;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\StaticPage;
use Konventix\Resources\Models\Plan;
use Konventix\Sponsoring\Models\Sponsor;

/*
 * Showcase slice SC-D, "Programme and community" (#636): content, Platform's
 * block CMS (pages and menu), agenda, gallery, FAQ and community of the demo
 * brand, per STORY.md. One seed for the whole file
 * (`seedShowcaseOncePerFileForTest()`); the footer is seeded before it to
 * prove the slice never touches it.
 *
 * The parts that read what another slice writes (Competition's announced
 * competitions and matches, Floor's published plan, the sponsors) are covered
 * by the last tests, which create those rows inside the test. The other five
 * slices are stubbed, so those rows are the test's alone and the file pins
 * Programme by itself; ShowcaseIntegrationTest runs the complete showcase.
 */
beforeEach(function (): void {
    Storage::fake(mediaDiskNameForTest());
    stubShowcaseSlicesForTest(array_values(array_diff(ShowcaseSeeder::SLICES, [ShowcaseProgrammeSlice::class])));

    seedShowcaseOncePerFileForTest($this, before: function (): void {
        app(DemoPlatformSeeder::class)->seedFooter(Operator::query()->orderBy('created_at')->firstOrFail());
        programmeFooterBeforeForTest(programmeFooterRowsForTest());
    });

    app(BrandContext::class)->set(showcaseBrandForTest());
});

/**
 * The operator-wide footer's rows as JSON, per table.
 *
 * @return array<string, list<string>>
 */
function programmeFooterRowsForTest(): array
{
    $rows = [];

    foreach (['footer_columns', 'footer_links'] as $table) {
        $rows[$table] = DB::table($table)->get()->map(fn (object $row): string => (string) json_encode((array) $row))->sort()->values()->all();
    }

    return $rows;
}

/**
 * The footer as it was before the seed; `$snapshot` sets it.
 *
 * @param  array<string, list<string>>|null  $snapshot
 * @return array<string, list<string>>
 */
function programmeFooterBeforeForTest(?array $snapshot = null): array
{
    static $before = [];

    if ($snapshot !== null) {
        $before = $snapshot;
    }

    return $before;
}

function programmeEventForTest(ShowcaseStage $stage): Event
{
    $slug = $stage === ShowcaseStage::Live ? null : $stage->slug(CarbonImmutable::now());

    return Event::query()
        ->when(
            $slug === null,
            fn ($query) => $query->where('slug', 'like', ShowcaseStage::LIVE_SLUG_PREFIX.'%')->orderByDesc('starts_at'),
            fn ($query) => $query->where('slug', $slug),
        )
        ->firstOrFail();
}

function programmeShowcaseEventForTest(ShowcaseStage $stage): ShowcaseEvent
{
    return new ShowcaseEvent(programmeEventForTest($stage), $stage);
}

/**
 * A context like the orchestrator hands the slices, rebuilt from the
 * database, for the tests that call a helper of the slice again.
 */
function programmeContextForTest(): ShowcaseContext
{
    $brand = showcaseBrandForTest();
    $media = MediaItem::query()->get()->keyBy('original_filename');

    return new ShowcaseContext(
        brand: $brand,
        operator: Operator::query()->orderBy('created_at')->firstOrFail(),
        venues: Venue::query()->orderBy('name')->get(),
        personas: collect(Persona::cases())->mapWithKeys(fn (Persona $persona): array => [
            $persona->value => User::query()->where('email', $persona->email())->sole(),
        ])->all(),
        members: User::query()->where('email', 'like', ShowcasePeopleSeeder::MEMBER_EMAIL_PREFIX.'%')->orderBy('email')->get(),
        media: array_filter([
            'logo' => $media->get('konventix-demo-logo.png'),
            'hero' => $media->get('konventix-demo-hero.jpg'),
        ]),
        dispatcher: app(ActionDispatcher::class),
        clock: new ShowcaseClock,
        pin: fn (Brand $brand, Closure $callback): mixed => app(BrandContext::class)->withBrand($brand, $callback),
        output: fn (string $line) => null,
    );
}

/**
 * Row counts of every table the seed writes to, for the "nothing twice" test.
 *
 * @return array<string, int>
 */
function programmeRowCountsForTest(): array
{
    $skipped = ['migrations', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'sessions'];
    $counts = [];

    foreach (Schema::getTables() as $table) {
        $name = (string) $table['name'];

        if (($table['schema'] ?? 'public') !== 'public' || in_array($name, $skipped, true) || str_starts_with($name, 'pulse_')) {
            continue;
        }

        $counts[$name] = DB::table($name)->count();
    }

    return $counts;
}

function programmeMemberForTest(int $number): User
{
    return User::query()->where('email', ShowcasePeopleSeeder::memberEmail($number))->sole();
}

/**
 * @return Collection<int, ContentEntry>
 */
function programmeEntriesForTest(): Collection
{
    return ContentEntry::query()->get()->keyBy('slug');
}

/**
 * @return array<string, mixed>
 */
function programmePropsForTest(TestResponse $response): array
{
    return $response->viewData('page')['props'];
}

function programmeGuestGetForTest(string $path): TestResponse
{
    return test()->get('http://demo.localhost'.$path);
}

it('writes the help page: categories, a draft, a members-only question and an answer with a picture', function () {
    $categories = FaqCategory::query()->orderBy('position')->get();
    $entries = FaqEntry::query()->get();

    expect($categories->pluck('title')->all())->toBe(['Tickets und Anmeldung', 'Anreise und vor Ort', 'Turniere', 'Hinweise für die Crew'])
        ->and($categories->filter(fn (FaqCategory $category): bool => $category->published_at === null)->pluck('title')->all())->toBe(['Hinweise für die Crew'])
        ->and($entries)->toHaveCount(12)
        // One draft question in a published category, one for members only.
        ->and($entries->filter(fn (FaqEntry $entry): bool => $entry->published_at === null)->pluck('slug')->all())->toBe(['gutscheine-und-aktionen'])
        ->and($entries->where('visibility.value', 'members')->pluck('slug')->all())->toBe(['wie-melde-ich-ein-spielergebnis']);

    // The picture comes from the brand's media library and is recorded as used.
    $withImage = $entries->firstWhere('slug', 'wie-finde-ich-die-halle');

    expect($withImage->answer)->toContain('![Die Demo-Halle am Hafen von innen](media:')
        ->and(DB::table('media_usages')->where('module', 'faq')->where('entity_id', $withImage->getKey())->exists())->toBeTrue();

    // A guest sees three categories and nine questions; the draft category,
    // the draft question and the members-only one stay off the page.
    $guest = programmePropsForTest(programmeGuestGetForTest('/help')->assertSuccessful());
    $visible = fn (array $props): Collection => collect($props['categories'])->flatMap(fn (array $category): array => $category['entries']);

    expect($guest['categories'])->toHaveCount(3)
        ->and($visible($guest))->toHaveCount(9)
        ->and($visible($guest)->pluck('slug')->all())->not->toContain('wie-melde-ich-ein-spielergebnis')
        ->and($visible($guest)->pluck('slug')->all())->not->toContain('gutscheine-und-aktionen')
        ->and($visible($guest)->firstWhere('slug', 'wie-finde-ich-die-halle')['answerHtml'])->toContain('<img');

    // A signed-in member also gets the members-only question.
    $member = programmePropsForTest(test()->actingAs(User::query()->where('email', Persona::Anna->email())->sole())->get('http://demo.localhost/help')->assertSuccessful());

    expect($visible($member))->toHaveCount(10)
        ->and($visible($member)->pluck('slug')->all())->toContain('wie-melde-ich-ein-spielergebnis');
});

it('writes the pages and the menu, and leaves the operator footer alone', function () {
    $presale = programmeEventForTest(ShowcaseStage::Presale);
    $pages = StaticPage::query()->get()->keyBy('slug');

    // Seating and the competition, sponsor and list blocks wait for the other
    // slices (see the seams test below); the rest is here.
    expect($pages->keys()->sort()->values()->all())->toBe(['about', 'home', 'tournaments'])
        ->and($pages->every(fn (StaticPage $page): bool => $page->published_at !== null))->toBeTrue();

    $home = collect($pages['home']->blocks?->toArray())->keyBy('type');
    $types = collect($pages['home']->blocks?->toArray())->pluck('type')->all();

    expect(array_slice($types, 0, 7))->toBe(['hero', 'event-hero', 'countdown', 'ticket-stats', 'tickets-for-event', 'cards', 'latest-news'])
        ->and($types)->toContain('gallery-slider')
        ->and(end($types))->toBe('hero')
        ->and($home['event-hero']['data'])->toBe(['eventId' => $presale->getKey(), 'showCapacity' => true])
        ->and($home['countdown']['data']['eventId'])->toBe($presale->getKey())
        ->and($home['ticket-stats']['data']['eventId'])->toBe($presale->getKey())
        ->and($home['gallery-slider']['data']['galleryId'])->toBe(Gallery::query()->where('slug', 'impressionen-rueckblick')->value('id'))
        // The hero picture is recorded as used by the page.
        ->and(DB::table('media_usages')->where('module', 'platform')->where('entity_type', 'static_page')->where('entity_id', $pages['home']->getKey())->exists())->toBeTrue();

    // The menu holds what the modules do not put in the topbar themselves.
    $menu = BrandMenuItem::query()->orderBy('position')->get();

    expect($menu->pluck('kind')->all())->toBe([BrandMenuItemKind::Page, BrandMenuItemKind::Url])
        ->and($menu[0]->static_page_id)->toBe($pages['tournaments']->getKey())
        ->and($menu[1]->label)->toBe('Hilfe')
        ->and($menu[1]->url)->toBe('/help');

    // Rendered for a guest: the pages answer, the brand menu carries the entries.
    $home = programmeGuestGetForTest('/')->assertSuccessful();
    $labels = collect(programmePropsForTest($home)['brandMenu'])->pluck('label')->all();

    expect($labels)->toBe(['Turniere', 'Hilfe'])
        ->and(collect(programmePropsForTest($home)['blocks'])->pluck('key')->first())->toBe('hero');
    programmeGuestGetForTest('/pages/about')->assertSuccessful();
    programmeGuestGetForTest('/pages/tournaments')->assertSuccessful();

    // The footer, the operator's own, is as it was before the seed.
    expect(collect(programmeFooterBeforeForTest())->flatten()->isNotEmpty())->toBeTrue()
        ->and(programmeFooterRowsForTest())->toBe(programmeFooterBeforeForTest());
});

it('gives every event its tracks and places, and each stage its programme', function () {
    $stages = [
        ShowcaseStage::Presale->value => ['total' => 17, 'published' => 13, 'draft' => 3, 'cancelled' => 1],
        ShowcaseStage::Live->value => ['total' => 19, 'published' => 15, 'draft' => 3, 'cancelled' => 1],
        ShowcaseStage::Concluded->value => ['total' => 8, 'published' => 7, 'draft' => 0, 'cancelled' => 1],
        ShowcaseStage::Archived->value => ['total' => 8, 'published' => 7, 'draft' => 0, 'cancelled' => 1],
        ShowcaseStage::Announced->value => ['total' => 5, 'published' => 0, 'draft' => 5, 'cancelled' => 0],
        ShowcaseStage::Planning->value => ['total' => 5, 'published' => 0, 'draft' => 5, 'cancelled' => 0],
        ShowcaseStage::Cancelled->value => ['total' => 4, 'published' => 0, 'draft' => 0, 'cancelled' => 4],
    ];

    foreach ($stages as $stage => $expected) {
        $event = programmeEventForTest(ShowcaseStage::from($stage));
        $items = AgendaItem::query()->where('event_id', $event->getKey())->get()->countBy(fn (AgendaItem $item): string => $item->state->value);

        expect(Track::query()->where('event_id', $event->getKey())->orderBy('position')->pluck('name')->all())->toBe(['Bühne', 'Turniere', 'Orga'], $stage)
            ->and(Location::query()->where('event_id', $event->getKey())->count())->toBe(6, $stage)
            ->and(AgendaItem::query()->where('event_id', $event->getKey())->count())->toBe($expected['total'], $stage)
            ->and($items->get('published', 0))->toBe($expected['published'], $stage)
            ->and($items->get('draft', 0))->toBe($expected['draft'], $stage)
            ->and($items->get('cancelled', 0))->toBe($expected['cancelled'], $stage);
    }

    // The Turniertag's places are the gym's, at the second venue.
    $gym = programmeEventForTest(ShowcaseStage::Cancelled);

    expect(Location::query()->where('event_id', $gym->getKey())->pluck('name')->sort()->values()->all())->toBe(['Anmeldung', 'Eingang', 'Hallenmitte', 'Kiosk', 'Spielfeld', 'Turnierdesk'])
        ->and(Location::query()->where('event_id', $gym->getKey())->pluck('venue_id')->unique()->all())->toBe([Venue::query()->where('name', 'Demo-Turnhalle')->value('id')])
        ->and(AgendaItem::query()->where('event_id', $gym->getKey())->whereNull('cancelled_reason')->count())->toBe(0);
});

it('shows the shapes of an item: open at either end, past midnight, called off, pausing the tournaments', function () {
    foreach ([ShowcaseStage::Presale, ShowcaseStage::Live] as $stage) {
        $event = programmeEventForTest($stage);
        $items = AgendaItem::query()->where('event_id', $event->getKey())->get()->keyBy('title');

        expect($items['Einlass ab 10:00']->ends_at)->toBeNull()
            ->and($items['Einlass ab 10:00']->starts_at)->not->toBeNull()
            ->and($items['Frühstück bis 09:00']->starts_at)->toBeNull()
            ->and($items['Frühstück bis 09:00']->ends_at)->not->toBeNull()
            ->and($items['Freies Spielen und Nachtruhezone']->ends_at->setTimezone('Europe/Berlin')->toDateString())
            ->not->toBe($items['Freies Spielen und Nachtruhezone']->starts_at->setTimezone('Europe/Berlin')->toDateString())
            ->and($items['Bühnenprogramm: Live-Musik']->cancelled_reason)->toBe('Die Band ist erkrankt. Wir suchen Ersatz.')
            ->and($items['Pizza-Pause']->competition_pause->value)->toBe('slow')
            ->and((float) $items['Pizza-Pause']->competition_pause_factor)->toBe(0.5)
            ->and($items['Mittagspause']->competition_pause->value)->toBe('stop')
            ->and($items['Showmatch: Orga gegen Community']->state->value)->toBe('draft');
    }

    // The published pauses reached Competition's board as projected pauses.
    expect(DB::table('competition_pauses')->whereIn('event_id', [programmeEventForTest(ShowcaseStage::Presale)->getKey(), programmeEventForTest(ShowcaseStage::Live)->getKey()])->count())->toBe(4);
});

it('has an item now and one next on the live edition, the hub card Jetzt / Gleich', function () {
    $live = programmeEventForTest(ShowcaseStage::Live);
    $answer = app(NowNext::class)->forEvent($live->getKey(), $live->brand_id, now()->setTimezone('Europe/Berlin'), $live->slug);

    // The two anchors hang off the real now (`ShowcaseAgenda::nowAndNext`):
    // one is running, one starts later. Which titles the card shows also
    // depends on the fixed programme around this hour (at 16:05 "Teamfotos
    // vor der Bühne" at 16:30 comes before the anchor at 17:00), so only what
    // the seed guarantees is pinned: something runs, something follows.
    $anchors = AgendaItem::query()->where('event_id', $live->getKey())
        ->whereIn('title', ['Offenes Spielen und Setup-Rundgang', 'Pizza-Nachschub an der Kaffeebar'])
        ->get()->keyBy('title');
    $running = $anchors['Offenes Spielen und Setup-Rundgang'];
    $aheadStarts = CarbonImmutable::parse($anchors['Pizza-Nachschub an der Kaffeebar']->starts_at);

    expect($answer['now'])->not->toBeNull()
        ->and($answer['next'])->not->toBeNull()
        ->and(CarbonImmutable::parse($running->starts_at)->lte(now()) && CarbonImmutable::parse($running->ends_at)->gt(now()))->toBeTrue()
        ->and($aheadStarts->gt(now()))->toBeTrue();
});

it('serves the public programme of the presale and the live edition, and none of the unannounced ones', function () {
    $presale = programmeGuestGetForTest('/events/demo-lan-vorverkauf/programm')->assertSuccessful();
    $days = programmePropsForTest($presale)['days'];
    $titles = collect($days)->flatMap(fn (array $day): array => $day['rows'])->flatMap(fn (array $row): array => $row['cells'])->flatten(1)->pluck('title');

    expect($days)->toHaveCount(3)
        ->and($titles)->toContain('Eröffnung der Demo-LAN')
        // Drafts stay off the page; a called-off item stays, struck through.
        ->and($titles)->not->toContain('Showmatch: Orga gegen Community')
        ->and($titles)->toContain('Bühnenprogramm: Live-Musik')
        ->and(collect($days)->flatMap(fn (array $day): array => $day['rows'])->flatMap(fn (array $row): array => $row['cells'])->flatten(1)->firstWhere('title', 'Bühnenprogramm: Live-Musik')['cancelledReason'])->toBe('Die Band ist erkrankt. Wir suchen Ersatz.');

    programmeGuestGetForTest('/events/'.programmeEventForTest(ShowcaseStage::Live)->slug.'/programm')->assertSuccessful();
    programmeGuestGetForTest('/events/demo-lan-rueckblick/programm')->assertSuccessful();
    programmeGuestGetForTest('/events/demo-lan-planung/programm')->assertNotFound();
    programmeGuestGetForTest('/events/demo-lan-ankuendigung/programm')->assertNotFound();
    programmeGuestGetForTest('/events/demo-turniertag-abgesagt/programm')->assertNotFound();
});

it('tells the news of every stage', function () {
    $entries = programmeEntriesForTest();
    $event = fn (ShowcaseStage $stage): string => programmeEventForTest($stage)->getKey();
    $live = programmeEventForTest(ShowcaseStage::Live);
    $livePrefix = 'live-'.CarbonImmutable::instance($live->startsAtInstant())->setTimezone('Europe/Berlin')->format('Ymd');

    // Ankündigung: the teaser. Planung: a draft nobody released.
    expect($entries['save-the-date-demo-lan-ankuendigung']->state)->toBe(PublicationState::Published)
        ->and($entries['save-the-date-demo-lan-ankuendigung']->event_id)->toBe($event(ShowcaseStage::Announced))
        ->and($entries['planung-ideensammlung']->state)->toBe(PublicationState::Draft)
        ->and($entries['planung-ideensammlung']->published_at)->toBeNull();

    // Vorverkauf: the launch post with comments, a post scheduled for later,
    // one for signed-in readers and one that was withdrawn.
    expect($entries['vorverkauf-gestartet']->state)->toBe(PublicationState::Published)
        ->and($entries['vorverkauf-gestartet']->comments_enabled)->toBeTrue()
        ->and($entries['vorverkauf-gestartet']->event_id)->toBe($event(ShowcaseStage::Presale))
        ->and($entries['rocket-league-2on2-anmeldung-startet']->state)->toBe(PublicationState::Scheduled)
        ->and($entries['rocket-league-2on2-anmeldung-startet']->published_at->isAfter(now()->addDays(8)))->toBeTrue()
        // 18:00 on the event's clock, whatever zone the application stores in.
        ->and($entries['rocket-league-2on2-anmeldung-startet']->published_at->setTimezone('Europe/Berlin')->format('H:i'))->toBe('18:00')
        ->and($entries['crew-gesucht-demo-lan-vorverkauf']->audience)->toBe(Audience::LoggedIn)
        ->and($entries['early-bird-verlaengert']->state)->toBe(PublicationState::Unpublished);

    // Live: a welcome post and the urgent announcement to the admitted.
    expect($entries["{$livePrefix}-willkommen"]->state)->toBe(PublicationState::Published)
        ->and($entries["{$livePrefix}-dringend-halbfinale"]->type)->toBe(ContentType::Announcement)
        ->and($entries["{$livePrefix}-dringend-halbfinale"]->urgency)->toBe(Urgency::Urgent)
        ->and($entries["{$livePrefix}-dringend-halbfinale"]->notification_audience)->toBe(NotificationAudience::Admitted)
        ->and($entries["{$livePrefix}-dringend-halbfinale"]->mail_full_text)->toBeTrue()
        ->and($entries["{$livePrefix}-dringend-halbfinale"]->event_id)->toBe($live->getKey());

    // Rückblick: the programme post from back then and the after-show report.
    $concluded = programmeEventForTest(ShowcaseStage::Concluded);
    $start = CarbonImmutable::instance($concluded->startsAtInstant());
    $end = CarbonImmutable::instance($concluded->endsAtInstant());

    expect($entries['rueckblick-programm-steht']->published_at->equalTo($start->subDays(60)->addHour()))->toBeTrue()
        ->and($entries['rueckblick-nachbericht']->published_at->equalTo($end->addDays(2)))->toBeTrue()
        ->and($entries['rueckblick-nachbericht']->event_id)->toBe($concluded->getKey());

    // Archiv: two posts archived, the recap stays.
    expect($entries->filter(fn (ContentEntry $entry): bool => $entry->event_id === $event(ShowcaseStage::Archived))->map(fn (ContentEntry $entry): string => $entry->state->value)->sortKeys()->all())
        ->toBe(['archiv-anmeldung-offen' => 'archived', 'archiv-ergebnisse-tag-eins' => 'archived', 'archiv-nachbericht' => 'published']);

    // Turniertag: the sign-up post and the cancellation to the registered.
    expect($entries['turniertag-anmeldung-offen']->state)->toBe(PublicationState::Published)
        ->and($entries['turniertag-abgesagt-info']->type)->toBe(ContentType::Announcement)
        ->and($entries['turniertag-abgesagt-info']->urgency)->toBe(Urgency::Urgent)
        ->and($entries['turniertag-abgesagt-info']->notification_audience)->toBe(NotificationAudience::Registered)
        ->and($entries['turniertag-abgesagt-info']->event_id)->toBe($event(ShowcaseStage::Cancelled));
});

it('threads the comments: replies, a removed spam comment, a reported one', function () {
    $entries = programmeEntriesForTest();
    $comments = fn (string $slug): Collection => InteractionComment::query()
        ->where('module', 'content')
        ->where('subject_type', 'entry')
        ->where('subject_id', $entries[$slug]->getKey())
        ->get();

    foreach (['vorverkauf-gestartet' => [7, 2], 'rueckblick-nachbericht' => [7, 3]] as $slug => [$total, $replies]) {
        $thread = $comments($slug);

        expect($thread)->toHaveCount($total, $slug)
            ->and($thread->whereNotNull('parent_id'))->toHaveCount($replies, $slug)
            ->and($thread->where('state', CommentState::Removed))->toHaveCount(1, $slug);

        // One visible comment carries a reader's report.
        $reported = DB::table('interaction_reports')->whereIn('subject_id', $thread->modelKeys())->get();

        expect($reported)->toHaveCount(1, $slug)
            ->and($thread->firstWhere('id', $reported[0]->subject_id)->state)->toBe(CommentState::Visible);
    }

    // The editorial account answered inside a thread.
    $launch = $comments('vorverkauf-gestartet');
    $benId = User::query()->where('email', Persona::Ben->email())->value('id');
    $question = $launch->first(fn (InteractionComment $comment): bool => $comment->author_user_id === $benId && $comment->parent_id === null);

    expect($launch->where('parent_id', $question->getKey()))->toHaveCount(2)
        ->and($launch->firstWhere('author_user_id', programmeMemberForTest(1)->getKey())->parent_id)->toBe($question->getKey());
});

it('shows a guest the published news and a member the posts for members', function () {
    $guest = programmePropsForTest(programmeGuestGetForTest('/news')->assertSuccessful());
    $slugs = collect($guest['entries']['data'])->pluck('slug')->all();

    expect($slugs)->toContain('vorverkauf-gestartet')
        ->and($slugs)->toContain('rueckblick-nachbericht')
        // Not scheduled, withdrawn, archived, draft nor members-only.
        ->and($slugs)->not->toContain('rocket-league-2on2-anmeldung-startet')
        ->and($slugs)->not->toContain('early-bird-verlaengert')
        ->and($slugs)->not->toContain('archiv-anmeldung-offen')
        ->and($slugs)->not->toContain('planung-ideensammlung')
        ->and($slugs)->not->toContain('crew-gesucht-demo-lan-vorverkauf');

    $anna = User::query()->where('email', Persona::Anna->email())->sole();
    $member = programmePropsForTest(test()->actingAs($anna)->get('http://demo.localhost/news')->assertSuccessful());

    expect(collect($member['entries']['data'])->pluck('slug')->all())->toContain('crew-gesucht-demo-lan-vorverkauf');

    $thread = programmePropsForTest(programmeGuestGetForTest('/news/vorverkauf-gestartet')->assertSuccessful())['comments'];

    // The removed comment is a tombstone to readers, never its text.
    expect(json_encode($thread))->not->toContain('example.invalid/tickets');
});

it('publishes the retrospective gallery, keeps the archive one for members and holds the live one back as a draft', function () {
    $galleries = Gallery::query()->get()->keyBy('slug');
    $live = programmeEventForTest(ShowcaseStage::Live);
    $draftSlug = 'live-'.CarbonImmutable::instance($live->startsAtInstant())->setTimezone('Europe/Berlin')->format('Ymd').'-eindruecke';

    expect($galleries->keys()->sort()->values()->all())->toBe(['erinnerungen-archiv', 'impressionen-rueckblick', $draftSlug])
        ->and($galleries['impressionen-rueckblick']->visibility)->toBe(GalleryVisibility::Public)
        ->and($galleries['impressionen-rueckblick']->state)->toBe(GalleryState::Published)
        ->and($galleries['impressionen-rueckblick']->comment_mode)->toBe(CommentMode::Open)
        ->and($galleries['impressionen-rueckblick']->event_id)->toBe(programmeEventForTest(ShowcaseStage::Concluded)->getKey())
        ->and($galleries['erinnerungen-archiv']->visibility)->toBe(GalleryVisibility::Members)
        ->and($galleries['erinnerungen-archiv']->state)->toBe(GalleryState::Published)
        ->and($galleries['erinnerungen-archiv']->comment_mode)->toBe(CommentMode::Premoderated)
        ->and($galleries[$draftSlug]->state)->toBe(GalleryState::Draft)
        ->and($galleries[$draftSlug]->visibility)->toBe(GalleryVisibility::Event);

    // Six drawn photos with alt texts, five captions and the final as cover.
    $images = GalleryImage::query()->where('gallery_id', $galleries['impressionen-rueckblick']->getKey())->orderBy('sort_key')->get();

    expect($images)->toHaveCount(6)
        ->and($images->every(fn (GalleryImage $image): bool => $image->processing_state->value === 'ready'))->toBeTrue()
        ->and($images->whereNotNull('alt_text'))->toHaveCount(6)
        ->and($images->whereNotNull('caption'))->toHaveCount(5)
        ->and($galleries['impressionen-rueckblick']->cover_image_id)->toBe($images[2]->getKey())
        ->and(GalleryImage::query()->where('gallery_id', $galleries['erinnerungen-archiv']->getKey())->count())->toBe(3)
        ->and(GalleryImage::query()->where('gallery_id', $galleries[$draftSlug]->getKey())->count())->toBe(2);

    // Comments under the retrospective photos, with replies; one waits in the archive's queue.
    $thread = InteractionComment::query()->where('module', 'gallery')->whereIn('subject_id', $images->modelKeys())->get();
    $archived = InteractionComment::query()->where('module', 'gallery')->whereNotIn('subject_id', $images->modelKeys())->get();

    expect($thread)->toHaveCount(6)
        ->and($thread->whereNotNull('parent_id'))->toHaveCount(3)
        ->and($archived->pluck('state')->all())->toBe([CommentState::Pending]);
});

it('serves the galleries by their visibility', function () {
    $anna = User::query()->where('email', Persona::Anna->email())->sole();
    programmeGuestGetForTest('/gallery')->assertSuccessful();
    programmeGuestGetForTest('/gallery/impressionen-rueckblick')->assertSuccessful();
    programmeGuestGetForTest('/gallery/erinnerungen-archiv')->assertNotFound();
    test()->actingAs($anna)->get('http://demo.localhost/gallery/erinnerungen-archiv')->assertSuccessful();
    programmeGuestGetForTest('/gallery/live-'.CarbonImmutable::instance(programmeEventForTest(ShowcaseStage::Live)->startsAtInstant())->setTimezone('Europe/Berlin')->format('Ymd').'-eindruecke')->assertNotFound();

    // The ended event's page lists its gallery with the cover.
    $landing = programmePropsForTest(programmeGuestGetForTest('/events/demo-lan-rueckblick')->assertSuccessful());
    $section = collect($landing['slotsAfter'])->firstWhere('component', 'gallery/EventGalleriesSection');

    expect($section['props']['galleries'])->toHaveCount(1)
        ->and($section['props']['galleries'][0]['slug'])->toBe('impressionen-rueckblick')
        ->and($section['props']['galleries'][0]['imageCount'])->toBe(6)
        ->and($section['props']['galleries'][0]['coverAlt'])->toBe('Zwei Teams spielen das Finale vor Publikum auf der Bühne');
});

it('gives the personas and some members a profile to look at, with walls', function () {
    $anna = User::query()->where('email', Persona::Anna->email())->sole();

    // The community's read model carries what the owners saved.
    expect(CommunityProfile::query()->find($anna->getKey())->tagline)->toBe('Seit Jahren auf jeder Demo-LAN dabei')
        ->and(CommunityProfile::query()->find($anna->getKey())->status_emoji)->toBe('🎮')
        ->and(CommunityProfile::query()->find($anna->getKey())->social_links)->toBe(['steam' => 'demo-anna'])
        ->and(CommunityProfile::query()->find(programmeMemberForTest(3)->getKey())->tagline)->toBe('Rocket League seit Tag eins')
        ->and(CommunityProfile::query()->find(programmeMemberForTest(21)->getKey())->social_links)->toBe(['twitch' => 'demo_stream_21'])
        ->and(CommunityProfile::query()->whereNotNull('tagline')->count())->toBeGreaterThanOrEqual(17);

    // Anna's page for a guest, and her wall for a member: two visitors and her answer.
    $guestView = programmePropsForTest(programmeGuestGetForTest('/u/demo-anna')->assertSuccessful());

    expect($guestView['profile']['tagline'])->toBe('Seit Jahren auf jeder Demo-LAN dabei')
        ->and($guestView['comments'])->toBeNull();

    $ben = User::query()->where('email', Persona::Ben->email())->sole();
    $wall = InteractionComment::query()->where('module', 'community')->where('subject_id', $anna->getKey())->get();

    expect($wall)->toHaveCount(3)
        ->and($wall->whereNotNull('parent_id'))->toHaveCount(1)
        ->and(programmePropsForTest(test()->actingAs($ben)->get('http://demo.localhost/u/demo-anna')->assertSuccessful())['comments']['total'] ?? null)->toBe(3)
        // Three more members hold a wall besides the four personas.
        ->and(InteractionComment::query()->where('module', 'community')->distinct()->count('subject_id'))->toBe(7);
});

it('blocks one profile with a reason and 404s its page', function () {
    $blocked = programmeMemberForTest(ShowcaseCommunity::BLOCKED_MEMBER);
    $member = CommunityMember::query()->where('user_id', $blocked->getKey())->sole();

    expect($member->hidden_at)->not->toBeNull()
        ->and($member->hidden_reason)->toContain('Werbung')
        ->and($member->hidden_by_user_id)->toBe(programmeMemberForTest(1)->getKey())
        ->and(CommunityMember::query()->whereNotNull('hidden_at')->count())->toBe(1);

    test()->actingAs(User::query()->where('email', Persona::Anna->email())->sole())->get('http://demo.localhost/u/'.$blocked->username)->assertNotFound();
});

it('fills the running shoutbox, mutes one participant after an advertising line and keeps the closed rooms', function () {
    $live = programmeEventForTest(ShowcaseStage::Live);
    $room = Room::query()->where('subject_id', $live->getKey())->sole();
    $lines = Message::query()->where('room_id', $room->getKey())->orderBy('created_at')->get();

    expect($room->closed_at)->toBeNull()
        ->and($lines)->toHaveCount(18)
        ->and($lines->pluck('source')->unique()->map->value->all())->toBe(['web'])
        // History across the event's days, up to a few minutes ago.
        ->and($lines->first()->created_at->isBefore(now()->subHours(11)))->toBeTrue()
        ->and($lines->last()->created_at->isBefore(now()))->toBeTrue()
        ->and($lines->pluck('author_user_id')->unique()->count())->toBeGreaterThanOrEqual(9);

    // The first advertising line is a tombstone, the person is muted for the rest of the event.
    $removed = $lines->filter(fn (Message $line): bool => $line->deleted_at !== null);
    $mute = RoomMute::query()->where('room_id', $room->getKey())->sole();

    expect($removed)->toHaveCount(1)
        ->and($removed->first()->author_user_id)->toBe($mute->user_id)
        ->and($removed->first()->deleted_reason)->not->toBeEmpty()
        ->and($lines->where('author_user_id', $mute->user_id))->toHaveCount(2)
        ->and($mute->expires_at)->toBeNull()
        ->and($mute->reason)->toBe('Wiederholte Werbung im Shoutbox.');

    // Nobody wrote more than the room allows per ten seconds in all.
    expect($lines->groupBy('author_user_id')->map->count()->max())->toBeLessThanOrEqual(5);

    // Rückblick and Archiv: their histories went in before the doors closed,
    // so the rooms are closed now (the retention clock sweeps them later).
    foreach ([[ShowcaseStage::Concluded, 8], [ShowcaseStage::Archived, 5]] as [$stage, $count]) {
        $closed = Room::query()->where('subject_id', programmeEventForTest($stage)->getKey())->sole();

        expect($closed->closed_at)->not->toBeNull()
            ->and(Message::query()->where('room_id', $closed->getKey())->count())->toBe($count);
    }

    expect(Room::query()->count())->toBe(3);
});

it('keeps match chat for the integration pass: skipped without a match, written with one', function () {
    $context = programmeContextForTest();
    $live = programmeShowcaseEventForTest(ShowcaseStage::Live);

    // No match yet (Competition slice): a note, no room.
    $notes = [];
    $quiet = new ShowcaseContext(
        $context->brand(),
        $context->operator(),
        $context->venues(),
        collect(Persona::cases())->mapWithKeys(fn (Persona $persona): array => [$persona->value => $context->persona($persona)])->all(),
        $context->members(),
        $context->media(),
        app(ActionDispatcher::class),
        new ShowcaseClock,
        fn (Brand $brand, Closure $callback): mixed => app(BrandContext::class)->withBrand($brand, $callback),
        function (string $line) use (&$notes): void {
            $notes[] = $line;
        },
    );
    app(ShowcaseCommunity::class)->matchChat($quiet, $live);

    expect($notes)->toHaveCount(1)
        ->and($notes[0])->toContain('match chat skipped');

    // A match of Team David against another team, with players on both sides.
    $cup = Competition::factory()->forEvent($live->event->getKey())->create(['name' => 'CS2 5on5 Cup', 'discipline_id' => Discipline::factory()->videoGame()->create()->getKey()]);
    $davids = CompetitionTeam::factory()->forEvent($live->event->getKey())->create(['name' => 'Team David']);
    $others = CompetitionTeam::factory()->forEvent($live->event->getKey())->create(['name' => 'Team Gegner']);
    $slots = [];

    foreach ([$davids, $others] as $position => $team) {
        $entrant = Entrant::factory()->create(['competition_id' => $cup->getKey(), 'competition_team_id' => $team->getKey()]);
        $slots[] = [$entrant, $position];
    }

    $match = CompetitionMatch::factory()->create(['competition_id' => $cup->getKey(), 'state' => MatchState::Scheduled, 'scheduled_at' => now()->addHour()]);

    foreach ($slots as [$entrant, $position]) {
        $slot = new MatchSlot(['entrant_id' => $entrant->getKey(), 'position' => $position]);
        $slot->forceFill(['competition_match_id' => $match->getKey()])->save();
    }

    foreach ([[$davids, $context->persona(Persona::David), TeamRole::Captain], [$davids, programmeMemberForTest(40), TeamRole::Member], [$others, programmeMemberForTest(41), TeamRole::Captain], [$others, programmeMemberForTest(42), TeamRole::Member]] as [$team, $user, $role]) {
        $member = new CompetitionTeamMember(['user_id' => $user->getKey(), 'role' => $role]);
        $member->forceFill(['competition_team_id' => $team->getKey()])->save();
    }

    app(ShowcaseCommunity::class)->matchChat($context, $live);

    $room = Room::query()->where('subject_id', $match->getKey())->sole();
    $lines = Message::query()->where('room_id', $room->getKey())->orderBy('created_at')->get();

    expect($lines)->toHaveCount(5)
        ->and($lines->first()->author_user_id)->toBe($context->persona(Persona::David)->getKey())
        ->and($lines->pluck('author_user_id')->unique()->count())->toBe(3);
});

it('fills the pages and the competition selection once Competition, Floor and Sponsoring have written theirs', function () {
    $context = programmeContextForTest();
    $presale = programmeEventForTest(ShowcaseStage::Presale);
    $live = programmeEventForTest(ShowcaseStage::Live);
    $concluded = programmeEventForTest(ShowcaseStage::Concluded);

    // The prerequisites the other slices write, made here.
    $competitions = [];
    $announce = function (Event $event, string $name) use (&$competitions): void {
        $competition = Competition::factory()->forEvent($event->getKey())->create(['name' => $name]);
        agendaPublishedCompetition(showcaseBrandForTest(), $event->getKey(), ['competitionId' => $competition->getKey(), 'name' => $name, 'slug' => $competition->slug]);
        $competitions[$event->getKey().$name] = $competition;
    };

    $announce($presale, 'CS2 5on5 Cup');
    $announce($live, 'CS2 5on5 Cup');
    $announce($concluded, 'CS2 5on5 Cup');
    Sponsor::factory()->count(3)->create();
    Sponsor::factory()->inactive()->create();
    $plan = Plan::factory()->forEvent($presale->getKey())->published()->create(['name' => 'Saalplan']);

    // The selection puts the event's competitions under the track Turniere ...
    $agenda = app(ShowcaseAgenda::class);
    $showcase = programmeShowcaseEventForTest(ShowcaseStage::Presale);
    $turniere = Track::query()->where('event_id', $presale->getKey())->where('name', 'Turniere')->value('id');

    expect($agenda->selectCompetitions($context, $showcase))->toBeTrue();

    $selection = fn (): Collection => CompetitionEntry::query()->where('event_id', $presale->getKey())->orderBy('position')->get();

    expect($selection()->pluck('competition_id')->all())->toBe([$competitions[$presale->getKey().'CS2 5on5 Cup']->getKey()])
        ->and($selection()->pluck('track_id')->unique()->all())->toBe([$turniere]);

    // ... a competition announced later is appended, the first stays where it is,
    // and a repeated call changes nothing.
    $announce($presale, 'Rocket League 2on2');

    expect($agenda->selectCompetitions($context, $showcase))->toBeTrue()
        ->and($selection()->pluck('competition_id')->all())->toBe([
            $competitions[$presale->getKey().'CS2 5on5 Cup']->getKey(),
            $competitions[$presale->getKey().'Rocket League 2on2']->getKey(),
        ])
        ->and($selection()->pluck('position')->all())->toBe([0, 1])
        ->and($agenda->selectCompetitions($context, $showcase))->toBeTrue()
        ->and($selection())->toHaveCount(2)
        // An event without announced competitions has no selection.
        ->and($agenda->selectCompetitions($context, programmeShowcaseEventForTest(ShowcaseStage::Planning)))->toBeFalse();

    // A page written before they existed is not changed; one that does not exist is built whole.
    StaticPage::query()->whereIn('slug', ['home', 'tournaments'])->delete();
    BrandMenuItem::query()->delete();
    app(ShowcasePages::class)->seed($context);

    $pages = StaticPage::query()->get()->keyBy('slug');
    $types = fn (string $slug): array => collect($pages[$slug]->blocks?->toArray())->pluck('type')->all();
    $blocks = fn (string $slug): Collection => collect($pages[$slug]->blocks?->toArray());

    expect($pages->keys()->sort()->values()->all())->toBe(['about', 'home', 'seating', 'tournaments'])
        ->and($types('home'))->toContain('competition-list', 'sponsors', 'gallery-slider')
        ->and($blocks('home')->firstWhere('type', 'sponsors')['data']['sponsorIds'])->toHaveCount(4)
        ->and($types('seating'))->toBe(['text', 'public-seatplan'])
        ->and($blocks('seating')->firstWhere('type', 'public-seatplan')['data'])->toBe([
            'eventId' => $presale->getKey(),
            'planId' => $plan->getKey(),
            'showLegend' => true,
            'showStations' => true,
            'showAnnotations' => true,
        ])
        ->and($types('tournaments'))->toBe(['text', 'competition-list', 'competition-list', 'competition-list', 'competition-widget', 'competition-signup-countdown', 'competition-prizes'])
        ->and($blocks('tournaments')->where('type', 'competition-list')->pluck('data.heading')->all())->toBe(['Läuft gerade', 'Anmeldung offen: Demo-LAN Vorverkauf', 'Ergebnisse der Demo-LAN Rückblick']);

    // The menu now carries Turniere, Sitzplan and Hilfe in that order.
    $menu = BrandMenuItem::query()->orderBy('position')->get();

    expect($menu->map(fn (BrandMenuItem $item): ?string => $item->label ?? StaticPage::query()->find($item->static_page_id)?->title)->all())->toBe(['Turniere', 'Sitzplan', 'Hilfe']);
    programmeGuestGetForTest('/pages/seating')->assertSuccessful();
    programmeGuestGetForTest('/pages/tournaments')->assertSuccessful();
    programmeGuestGetForTest('/')->assertSuccessful();
});

it('rolls the live edition over: a fresh programme, news and shoutbox, and the tournaments page follows it', function () {
    $context = programmeContextForTest();
    $previous = programmeEventForTest(ShowcaseStage::Live);

    // The tournaments page lists the running edition's competitions.
    Competition::factory()->forEvent($previous->getKey())->create(['name' => 'CS2 5on5 Cup']);
    StaticPage::query()->where('slug', 'tournaments')->delete();
    BrandMenuItem::query()->delete();
    app(ShowcasePages::class)->seed($context);

    $listed = fn (): Collection => collect(StaticPage::query()->where('slug', 'tournaments')->sole()->blocks?->toArray())->where('type', 'competition-list')->pluck('data.eventId');

    expect($listed()->all())->toBe([$previous->getKey()]);

    $before = [
        'items' => AgendaItem::query()->where('event_id', $previous->getKey())->count(),
        'messages' => Message::query()->count(),
        'entries' => ContentEntry::query()->count(),
    ];

    $this->travel(4)->days();
    [$exitCode] = runShowcaseSeedForTest();

    $next = Event::query()->where('slug', 'like', ShowcaseStage::LIVE_SLUG_PREFIX.'%')->orderByDesc('starts_at')->first();
    $prefix = 'live-'.CarbonImmutable::instance($next->startsAtInstant())->setTimezone('Europe/Berlin')->format('Ymd');

    // Only what the seed guarantees, as in the now-and-next test above: which
    // title runs depends on the hour (from 12:00 to 12:30 "Mittagspause" began
    // after the anchor, which starts half an hour before the current half hour).
    $nowAndNext = app(NowNext::class)->forEvent($next->getKey(), $next->brand_id, now()->setTimezone('Europe/Berlin'), $next->slug);

    expect($exitCode)->toBe(0)
        ->and($next->getKey())->not->toBe($previous->getKey())
        // The new edition has its own programme, now and next included.
        ->and(AgendaItem::query()->where('event_id', $next->getKey())->count())->toBe(19)
        ->and($nowAndNext['now'])->not->toBeNull()
        ->and($nowAndNext['next'])->not->toBeNull()
        // Its news carry the new date in their slug, so nothing collides with the old edition's.
        ->and(ContentEntry::query()->whereIn('slug', ["{$prefix}-willkommen", "{$prefix}-dringend-halbfinale"])->count())->toBe(2)
        ->and(Gallery::query()->where('slug', "{$prefix}-eindruecke")->exists())->toBeTrue()
        ->and(Message::query()->where('room_id', Room::query()->where('subject_id', $next->getKey())->value('id'))->count())->toBe(18)
        // The old edition kept what it had, and the page follows the new one.
        ->and(AgendaItem::query()->where('event_id', $previous->getKey())->count())->toBe($before['items'])
        ->and($listed()->all())->toBe([$next->getKey()])
        ->and(ContentEntry::query()->count())->toBeGreaterThan($before['entries'])
        ->and(Message::query()->count())->toBeGreaterThan($before['messages']);
});

it('creates nothing when setUp and finish run again', function () {
    $context = programmeContextForTest();
    $slice = app(ShowcaseProgrammeSlice::class);
    $counts = programmeRowCountsForTest();

    $slice->setUp($context);
    $slice->finish($context);

    $changed = collect(programmeRowCountsForTest())->filter(fn (int $count, string $table): bool => $count !== ($counts[$table] ?? 0));

    expect($changed->all())->toBe([]);
});
