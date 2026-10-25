<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Database\Seeders\Demo\DemoPlatformSeeder;
use Database\Seeders\Demo\Showcase\Persona;
use Database\Seeders\Demo\Showcase\ShowcaseBrandSeeder;
use Database\Seeders\Demo\Showcase\ShowcaseClock;
use Database\Seeders\Demo\Showcase\ShowcasePeopleSeeder;
use Database\Seeders\Demo\Showcase\ShowcaseStage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Konventix\Compliance\Database\Seeders\OperatorLegalTextsSeeder;
use Konventix\Event\Actions\PublishEvent;
use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Event\Enums\EventVisibility;
use Konventix\Event\Models\Event;
use Konventix\Identity\Enums\ProfileVisibility;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\AdminFavorite;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Permissions\MaterializeDefaultRoles;
use Konventix\Registration\Actions\SubmitRegistration;
use Konventix\Registration\Data\SubmitRegistrationData;
use Konventix\Registration\Models\RegistrationType;
use Laravel\Pennant\Feature;

/*
 * The showcase foundation (`konventix:seed --showcase`, #631, decision log
 * Round 19): one seed for the whole file (`seedShowcaseOncePerFileForTest()`).
 * Before it runs, a "real" brand with members, an event, a footer, operator
 * legal texts, a catalogue theme and a favorite is put in place, and every
 * table is snapshotted; the safety test compares against that snapshot. The
 * re-run and roll-over tests run the seed a second time on top of the shared
 * one and roll their writes back like any test. The refusals live in
 * ShowcaseRefusalsTest, the clock and the timeline in ShowcaseClockTest.
 */
beforeEach(function (): void {
    Storage::fake(mediaDiskNameForTest());

    seedShowcaseOncePerFileForTest($this, before: function (): void {
        showcaseForeignFixtureForTest();
        showcaseForeignSnapshotForTest(showcaseTableSnapshotForTest());
    });
});

/**
 * A brand the operator really runs, with what the showcase must never touch:
 * members, an event, roles and modules, plus the operator-wide footer, legal
 * texts, theme catalogue and a console favorite.
 */
function showcaseForeignFixtureForTest(): void
{
    $operator = Operator::query()->orderBy('created_at')->firstOrFail();
    $real = Brand::factory()->withDomain('real-lan.example')->create(['name' => 'Real LAN e.V.', 'slug' => 'real-lan']);

    app(BrandContext::class)->set($real);

    $members = User::factory()->count(3)->create();
    $members->each(fn (User $member) => BrandMembership::query()->create(['user_id' => $member->getKey(), 'first_seen_at' => now()->subYear()]));
    Event::factory()->create(['name' => 'Real LAN 2026', 'slug' => 'real-lan-2026', 'state' => EventLifecycleState::Published]);
    app(MaterializeDefaultRoles::class)->handle($real);
    Feature::for($real)->activate(app(ModuleGate::class)->featureName('competition'));

    app(BrandContext::class)->forget();

    $platform = app(DemoPlatformSeeder::class);
    $platform->seedFooter($operator);
    $platform->seedThemeCatalogue(collect([$real]));
    AdminFavorite::query()->create(['user_id' => $members->first()->getKey(), 'url' => '/admin/events', 'label' => 'Events', 'position' => 1]);
    app(OperatorLegalTextsSeeder::class)->run();
}

/**
 * Every row of every table, as JSON per row, keyed by table. Infrastructure
 * tables the framework writes on its own are left out.
 *
 * @return array<string, list<string>>
 */
function showcaseTableSnapshotForTest(): array
{
    $skipped = ['migrations', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'sessions'];
    $snapshot = [];

    foreach (Schema::getTables() as $table) {
        $name = (string) $table['name'];

        if (($table['schema'] ?? 'public') !== 'public' || in_array($name, $skipped, true) || str_starts_with($name, 'pulse_')) {
            continue;
        }

        $rows = DB::table($name)->get()->map(fn (object $row): string => (string) json_encode((array) $row))->all();
        sort($rows);
        $snapshot[$name] = $rows;
    }

    return $snapshot;
}

/**
 * The snapshot taken before the shared seed ran; `$snapshot` sets it.
 *
 * @param  array<string, list<string>>|null  $snapshot
 * @return array<string, list<string>>
 */
function showcaseForeignSnapshotForTest(?array $snapshot = null): array
{
    static $before = [];

    if ($snapshot !== null) {
        $before = $snapshot;
    }

    return $before;
}

/**
 * Row counts of every table the snapshot covers.
 *
 * @return array<string, int>
 */
function showcaseRowCountsForTest(): array
{
    return array_map(count(...), showcaseTableSnapshotForTest());
}

function showcasePersonaPasswordForTest(): string
{
    preg_match('/Persona password for all seven personas \(shown only now\): ([A-Za-z0-9]+)/', showcaseSeedOutputForTest(), $match);

    return $match[1] ?? '';
}

it('seeds the brand, its modules, seven events, the personas and the members', function () {
    $brand = showcaseBrandForTest();

    expect($brand->name)->toBe('Konventix Demo')
        ->and($brand->locale)->toBe('de')
        ->and($brand->theme_tokens['accent'] ?? null)->toBe(ShowcaseBrandSeeder::ACCENT)
        ->and($brand->logo_media_id)->not->toBeNull()
        ->and($brand->favicon_media_id)->toBe($brand->logo_media_id)
        ->and($brand->domains()->where('is_primary', true)->value('host'))->toBe('demo.localhost');

    // Every gateable module but the scaffold and the operator-level API.
    $gate = app(ModuleGate::class);

    foreach ($gate->gateableModuleNames() as $module) {
        expect(Feature::for($brand)->active($gate->featureName($module)))
            ->toBe(! in_array($module, ['newsletter', 'extensibility'], true), $module);
    }

    // The seven events, closed where their stage says so.
    $events = Event::withoutBrandScope()->where('brand_id', $brand->getKey())->orderBy('starts_at')->get()->keyBy('slug');
    $live = $events->first(fn (Event $event): bool => str_starts_with($event->slug, ShowcaseStage::LIVE_SLUG_PREFIX));

    expect($events)->toHaveCount(7)
        ->and($events['demo-lan-archiv']->state)->toBe(EventLifecycleState::Archived)
        ->and($events['demo-lan-rueckblick']->state)->toBe(EventLifecycleState::Concluded)
        ->and($live?->state)->toBe(EventLifecycleState::Running)
        ->and($live?->slug)->toBe('demo-lan-live-'.now('Europe/Berlin')->subDay()->format('Ymd'))
        ->and($events['demo-lan-vorverkauf']->state)->toBe(EventLifecycleState::Published)
        ->and($events['demo-lan-ankuendigung']->state)->toBe(EventLifecycleState::Announced)
        ->and($events['demo-lan-planung']->state)->toBe(EventLifecycleState::Draft)
        ->and($events['demo-lan-planung']->visibility)->toBe(EventVisibility::Unlisted)
        ->and($events['demo-turniertag-abgesagt']->state)->toBe(EventLifecycleState::Cancelled)
        ->and($events['demo-turniertag-abgesagt']->reason_code)->toBe('venue-unavailable')
        ->and($events['demo-turniertag-abgesagt']->days()->count())->toBe(1)
        ->and($events['demo-lan-vorverkauf']->starts_at->isFriday())->toBeTrue()
        ->and($events['demo-lan-vorverkauf']->days()->count())->toBe(3)
        ->and($events['demo-lan-vorverkauf']->description)->toStartWith('Der Vorverkauf läuft')
        ->and($events['demo-lan-vorverkauf']->seat_names_public)->toBeTrue();

    // The live edition covers today, and the Turniertag is the one event at the gym.
    expect(CarbonImmutable::instance($live->startsAtInstant())->isPast())->toBeTrue()
        ->and(CarbonImmutable::instance($live->endsAtInstant())->isFuture())->toBeTrue()
        ->and($events['demo-turniertag-abgesagt']->venues()->value('name'))->toBe(ShowcaseBrandSeeder::SECOND_VENUE)
        ->and($events['demo-lan-vorverkauf']->venues()->value('name'))->toBe(ShowcaseBrandSeeder::MAIN_VENUE);

    // The personas, with their roles on the demo brand.
    $personas = User::query()->where('email', 'like', '%@'.Persona::EMAIL_DOMAIN)->where('email', 'not like', ShowcasePeopleSeeder::MEMBER_EMAIL_PREFIX.'%')->get()->keyBy('email');
    $holders = fn (string $role): array => Role::query()->where('brand_id', $brand->getKey())->where('name', $role)->sole()->users()->pluck('email')->all();

    expect($personas->keys()->sort()->values()->all())->toBe(collect(Persona::cases())->map->email()->sort()->values()->all())
        ->and($holders('Helper'))->toBe([Persona::Clara->email()])
        ->and($holders('Entrance Staff'))->toBe([Persona::Hanna->email()])
        ->and($personas[Persona::Anna->email()]->profile_visibility)->toBe(ProfileVisibility::Public)
        ->and($personas[Persona::Anna->email()]->show_seat_publicly)->toBeTrue()
        ->and($personas[Persona::Anna->email()]->username)->toBe('demo-anna');

    // ~150 members, all enrolled on the demo brand alone.
    $members = User::query()->where('email', 'like', ShowcasePeopleSeeder::MEMBER_EMAIL_PREFIX.'%')->get();
    $memberships = BrandMembership::withoutBrandScope()->whereIn('user_id', [...$members->modelKeys(), ...$personas->map->getKey()->values()->all()])->get();

    expect($members)->toHaveCount(ShowcasePeopleSeeder::MEMBER_COUNT)
        ->and($memberships)->toHaveCount(ShowcasePeopleSeeder::MEMBER_COUNT + count(Persona::cases()))
        ->and($memberships->pluck('brand_id')->unique()->all())->toBe([$brand->getKey()])
        ->and($members->every(fn (User $member): bool => str_starts_with($member->username, 'demo-')))->toBeTrue()
        ->and($members->firstWhere('email', ShowcasePeopleSeeder::memberEmail(1))->created_at->isBefore(now()->subDays(800)))->toBeTrue();

    // The shared persona password is printed once and works; a member's does not.
    $password = showcasePersonaPasswordForTest();

    expect($password)->toHaveLength(16)
        ->and(Hash::check($password, $personas[Persona::Anna->email()]->password))->toBeTrue()
        ->and(Hash::check($password, $personas[Persona::Hanna->email()]->password))->toBeTrue()
        ->and(Hash::check($password, $members->first()->password))->toBeFalse()
        ->and(showcaseSeedOutputForTest())->toContain('http://demo.localhost');

    // Nothing of the dev baseline.
    expect(User::query()->whereIn('email', ['admin@konventix.test', 'test@example.com'])->exists())->toBeFalse()
        ->and(Operator::query()->where('name', 'Konventix Dev Operator')->exists())->toBeFalse()
        ->and(Operator::query()->count())->toBe(1)
        ->and(Brand::query()->where('slug', 'dev')->exists())->toBeFalse();
});

it('leaves every row it does not own as it found it', function () {
    $before = showcaseForeignSnapshotForTest();
    $after = showcaseTableSnapshotForTest();
    $demo = showcaseBrandForTest()->getKey();
    $foreignBrands = Brand::query()->whereKeyNot($demo)->pluck('id')->all();

    expect($before)->not->toBeEmpty()
        ->and($foreignBrands)->toHaveCount(2);

    foreach ($before as $table => $rows) {
        // Rows that existed before the run are all still there, byte for byte.
        expect(array_values(array_diff($rows, $after[$table] ?? [])))->toBe([], "{$table}: rows changed or removed");

        // And no row the run added belongs to another brand.
        if (Schema::hasColumn($table, 'brand_id')) {
            $added = array_diff($after[$table] ?? [], $rows);
            $foreign = array_filter($added, fn (string $row): bool => in_array(json_decode($row, true)['brand_id'] ?? null, $foreignBrands, true));

            expect(array_values($foreign))->toBe([], "{$table}: rows added for another brand");
        }
    }

    // Every account the run added is a showcase account.
    $addedUsers = array_diff($after['users'], $before['users']);

    expect(collect($addedUsers)->map(fn (string $row): string => json_decode($row, true)['email'])->reject(fn (string $email): bool => str_ends_with($email, '@'.Persona::EMAIL_DOMAIN))->all())->toBe([]);
});

it('creates nothing on a second run', function () {
    $counts = showcaseRowCountsForTest();
    $anna = User::query()->where('email', Persona::Anna->email())->sole();

    [$exitCode, $output] = runShowcaseSeedForTest();

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('Nothing to do')
        ->and($output)->toContain('The personas exist; their password is unchanged')
        ->and($output)->not->toContain('Persona password')
        ->and(showcaseRowCountsForTest())->toBe($counts)
        ->and(Hash::check(showcasePersonaPasswordForTest(), $anna->refresh()->password))->toBeTrue();
});

it('gives all seven personas a new password on request', function () {
    [$exitCode, $output] = runShowcaseSeedForTest(['--reset-persona-password' => true]);

    preg_match('/Persona password for all seven personas \(shown only now\): ([A-Za-z0-9]+)/', $output, $match);

    expect($exitCode)->toBe(0)
        ->and($match[1] ?? null)->not->toBeNull()
        ->and($match[1])->not->toBe(showcasePersonaPasswordForTest())
        ->and(User::query()->whereIn('email', collect(Persona::cases())->map->email()->all())->get()
            ->every(fn (User $persona): bool => Hash::check($match[1], $persona->password)))->toBeTrue();
});

it('concludes an ended live edition and adds a fresh one', function () {
    $brand = showcaseBrandForTest();
    $events = fn () => Event::withoutBrandScope()->where('brand_id', $brand->getKey());
    $previous = $events()->where('slug', 'like', ShowcaseStage::LIVE_SLUG_PREFIX.'%')->sole();

    $this->travel(4)->days();

    [$exitCode, $output] = runShowcaseSeedForTest();

    $next = 'demo-lan-live-'.now('Europe/Berlin')->subDay()->format('Ymd');
    $fresh = $events()->where('slug', $next)->sole();

    expect($exitCode)->toBe(0)
        ->and($output)->toContain($next)
        ->and($previous->refresh()->state)->toBe(EventLifecycleState::Concluded)
        ->and($previous->concluded_at->equalTo(CarbonImmutable::instance($previous->endsAtInstant())->addHour()))->toBeTrue()
        ->and($fresh->state)->toBe(EventLifecycleState::Running)
        ->and($fresh->name)->toBe('Demo-LAN Live '.now('Europe/Berlin')->subDay()->format('d.m.Y'))
        ->and($events()->count())->toBe(8)
        // The other six are untouched; only the live edition rolls over.
        ->and($events()->where('slug', 'demo-lan-vorverkauf')->value('state'))->toBe(EventLifecycleState::Published);
});

it('backdates the past events and their transitions', function () {
    $brand = showcaseBrandForTest();
    $event = fn (string $slug): Event => Event::withoutBrandScope()->where('brand_id', $brand->getKey())->where('slug', $slug)->sole();

    $concluded = $event('demo-lan-rueckblick');
    $archived = $event('demo-lan-archiv');
    $live = Event::withoutBrandScope()->where('brand_id', $brand->getKey())->where('slug', 'like', ShowcaseStage::LIVE_SLUG_PREFIX.'%')->sole();
    $start = CarbonImmutable::instance($concluded->startsAtInstant());
    $end = CarbonImmutable::instance($concluded->endsAtInstant());

    expect($concluded->created_at->equalTo($start->subDays(90)))->toBeTrue()
        ->and($concluded->published_at->equalTo($start->subDays(90)))->toBeTrue()
        ->and($concluded->concluded_at->equalTo($end->addHour()))->toBeTrue()
        ->and($archived->concluded_at->equalTo(CarbonImmutable::instance($archived->endsAtInstant())->addHour()))->toBeTrue()
        ->and($archived->archived_at->equalTo(CarbonImmutable::instance($archived->endsAtInstant())->addDays(30)))->toBeTrue()
        // The live edition was published a month before it opened; the
        // presale on the real clock.
        ->and($live->published_at->equalTo(CarbonImmutable::instance($live->startsAtInstant())->subDays(30)))->toBeTrue()
        ->and($event('demo-lan-vorverkauf')->published_at->isToday())->toBeTrue();
});

it('runs a registration Action and an event transition under the travelled clock', function () {
    $brand = showcaseBrandForTest();
    app(BrandContext::class)->set($brand);

    $presale = Event::query()->where('slug', 'demo-lan-vorverkauf')->sole();
    $type = RegistrationType::factory()->forEvent($presale->getKey())->create(['name' => 'Uhrtest']);
    $member = User::query()->where('email', ShowcasePeopleSeeder::memberEmail(1))->sole();
    $draft = Event::factory()->create(['slug' => 'uhrtest', 'state' => EventLifecycleState::Draft]);

    $clock = new ShowcaseClock;
    $moment = CarbonImmutable::parse('2025-03-14 18:30:00', 'UTC');
    $system = app(ActionDispatcher::class)->as(Actor::system('registration:showcase-seed'));

    [$registration, $realInside] = $clock->at($moment, function () use ($system, $type, $member, $draft, $clock): array {
        $registration = $system->dispatch(SubmitRegistration::class, $type, $member->getKey(), new SubmitRegistrationData(
            organizationName: null,
            billingRecipientName: null,
            billingEmail: null,
        ));
        app(ActionDispatcher::class)->as(Actor::system('event:showcase-seed'))
            ->dispatch(PublishEvent::class, $draft);

        return [$registration, $clock->real(fn (): bool => now()->isToday())];
    });

    expect($registration->created_at->equalTo($moment))->toBeTrue()
        ->and($registration->submitted_at->equalTo($moment))->toBeTrue()
        ->and($draft->refresh()->published_at->equalTo($moment))->toBeTrue()
        ->and($realInside)->toBeTrue()
        // The clock is back where it was.
        ->and(now()->isToday())->toBeTrue();
});
