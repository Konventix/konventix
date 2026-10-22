<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Konventix\Competition\Blocks\CompetitionBlockReader;
use Konventix\Competition\Blocks\CompetitionListBlock;
use Konventix\Competition\Blocks\CompetitionParticipantsBlock;
use Konventix\Competition\Blocks\CompetitionSignupCountdownBlock;
use Konventix\Competition\Blocks\CompetitionWidgetBlock;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Enums\SignupState;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Entrant;
use Konventix\Event\Events\EventDetailsUpdated;
use Konventix\Event\Events\EventPublished;
use Konventix\Event\Events\EventUnpublished;
use Konventix\Identity\Models\User;
use Konventix\Platform\Actions\SaveStaticPage;
use Konventix\Platform\Blocks\BlockCompositionRenderer;
use Konventix\Platform\Blocks\BlockRegistry;
use Konventix\Platform\Blocks\LimitsCacheTtl;
use Konventix\Platform\Blocks\ProvidesEditorContext;
use Konventix\Platform\Blocks\ViewerIndependent;
use Konventix\Platform\Data\UpdateStaticPageData;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\StaticPage;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;

/**
 * The page-builder blocks Competition registers (D-CMP-46, 0.34.0): the
 * competitions of an event with their signup state, one competition as a
 * widget, and the signup-close countdown. Participants have their own file.
 *
 * Every block reads only public facts under the brand's scope, is the same for
 * every viewer, and flips on the clock where the clock decides (a window
 * opening, a window closing). There is no waiting list (D-CMP-38).
 */

/**
 * A publicly listed event of the brand (running Competition, which the test
 * switched on: a helper cannot call the protected `withBrand()`) with one
 * published competition (discipline "Rocket Cars", 2v2) inside its signup
 * window.
 *
 * @param  array<string, mixed>  $competition
 * @return array{0: string, 1: Competition} the event's ULID and the competition
 */
function cmpBlocksFixture(Brand $brand, array $competition = []): array
{
    $eventId = competitionListedEvent($brand->getKey());
    $discipline = Discipline::factory()->create(['name' => 'Rocket Cars', 'team_size' => 2]);
    $model = Competition::factory()->forEvent($eventId)->create([
        'discipline_id' => $discipline->getKey(),
        'name' => 'Main Cup',
        'slug' => 'main-cup',
        'max_entrants' => 8,
        ...$competition,
    ]);

    return [$eventId, $model];
}

function cmpBlocksEntrants(Competition $competition, int $count, EntrantState $state = EntrantState::Registered): void
{
    Entrant::factory()->count($count)->create(['competition_id' => $competition->getKey(), 'state' => $state]);
}

it('registers the four blocks, offers them where Competition is on, and declares what each one is', function (): void {
    $brand = $this->withBrand();
    $registry = app(BlockRegistry::class);
    $keys = ['competition-list', 'competition-widget', 'competition-participants', 'competition-signup-countdown'];

    foreach ($keys as $key) {
        expect($registry->all())->toHaveKey($key)
            ->and($registry->resolveActive($key))->toBeNull();
    }

    $this->activateModule('competition', $brand);

    foreach ($keys as $key) {
        $type = $registry->resolveActive($key);

        expect($registry->editable())->toHaveKey($key)
            ->and($type->module())->toBe('competition')
            ->and($type)->toBeInstanceOf(ViewerIndependent::class)
            ->and($type)->toBeInstanceOf(ProvidesEditorContext::class);
    }

    // The three that flip on the clock say so; the participant list does not.
    expect($registry->resolveActive('competition-list'))->toBeInstanceOf(LimitsCacheTtl::class)
        ->and($registry->resolveActive('competition-widget'))->toBeInstanceOf(LimitsCacheTtl::class)
        ->and($registry->resolveActive('competition-signup-countdown'))->toBeInstanceOf(LimitsCacheTtl::class)
        ->and($registry->resolveActive('competition-participants'))->not->toBeInstanceOf(LimitsCacheTtl::class)
        ->and((new CompetitionListBlock)->defaultData())->toBe(['eventId' => '', 'heading' => null])
        ->and((new CompetitionWidgetBlock)->defaultData())->toBe(['competitionId' => '', 'heading' => null])
        ->and((new CompetitionSignupCountdownBlock)->defaultData())->toBe(['competitionId' => '', 'label' => null])
        ->and((new CompetitionParticipantsBlock)->defaultData())->toBe(['competitionId' => '', 'heading' => null, 'showMembers' => true])
        ->and((new CompetitionListBlock)->component())->toBe('competition/blocks/CompetitionListBlock')
        ->and((new CompetitionSignupCountdownBlock)->component())->toBe('competition/blocks/CompetitionCountdownBlock');
});

it('lists the event\'s competitions, soonest first, with the facts a visitor decides on', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$eventId, $main] = cmpBlocksFixture($brand, ['starts_at' => now()->addWeeks(3)]);
    $side = Competition::factory()->forEvent($eventId)->create([
        'discipline_id' => $main->discipline_id,
        'name' => 'Side Bracket',
        'slug' => 'side-bracket',
        'starts_at' => now()->addWeeks(2),
        'max_entrants' => null,
    ]);
    Competition::factory()->forEvent($eventId)->unpublished()->create(['name' => 'Secret Draft', 'slug' => 'secret-draft']);
    cmpBlocksEntrants($main, 3);
    cmpBlocksEntrants($side, 1, EntrantState::Incomplete);

    $props = (new CompetitionListBlock)->resolve(['eventId' => $eventId, 'heading' => '  ']);

    expect($props['found'])->toBeTrue()
        ->and($props['heading'])->toBe('SXLan 2027')
        ->and($props['eventName'])->toBe('SXLan 2027')
        ->and($props['timezone'])->toBe('Europe/Berlin')
        ->and($props['eventUrl'])->toBe('/events/event-'.strtolower($eventId).'/tournaments')
        ->and(array_column($props['competitions'], 'name'))->toBe(['Side Bracket', 'Main Cup'])
        ->and($props['competitions'][1])->toMatchArray([
            'slug' => 'main-cup',
            'url' => '/events/event-'.strtolower($eventId).'/tournaments/main-cup',
            'disciplineName' => 'Rocket Cars',
            'teamSize' => 2,
            'state' => 'open',
            'entrants' => 3,
            'maxEntrants' => 8,
        ])
        ->and($props['competitions'][1]['signupClosesAt'])->toBe($main->signup_closes_at->toIso8601String())
        ->and($props['competitions'][1]['startsAt'])->toBe($main->starts_at->toIso8601String())
        // An incomplete team holds a slot against the limit, as on the overview.
        ->and($props['competitions'][0])->toMatchArray(['entrants' => 1, 'maxEntrants' => null, 'state' => 'open']);

    expect((new CompetitionListBlock)->resolve(['eventId' => $eventId, 'heading' => 'Turniere'])['heading'])->toBe('Turniere');
});

it('reads a competition\'s signup state from its status, its window and its limit', function (string $case): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$eventId, $competition] = cmpBlocksFixture($brand);

    match ($case) {
        'upcoming' => $competition->forceFill(['signup_opens_at' => now()->addDay()])->save(),
        'open' => null,
        'full' => cmpBlocksEntrants($competition, 8),
        'closed-by-window' => $competition->forceFill(['signup_closes_at' => now()->subMinute()])->save(),
        'closed-by-status' => $competition->forceFill(['status' => CompetitionStatus::SignupClosed])->save(),
        'running' => $competition->forceFill(['status' => CompetitionStatus::Running])->save(),
        'finished' => $competition->forceFill(['status' => CompetitionStatus::Finished])->save(),
        'cancelled' => $competition->forceFill(['status' => CompetitionStatus::Cancelled])->save(),
    };

    $widget = (new CompetitionWidgetBlock)->resolve(['competitionId' => $competition->id, 'heading' => null]);
    $list = (new CompetitionListBlock)->resolve(['eventId' => $eventId, 'heading' => null]);
    $state = str_replace(['-by-window', '-by-status'], '', $case);

    expect($widget['found'])->toBeTrue()
        ->and($widget['competition']['state'])->toBe($state)
        ->and($list['competitions'][0]['state'])->toBe($state);
})->with(['upcoming', 'open', 'full', 'closed-by-window', 'closed-by-status', 'running', 'finished', 'cancelled']);

it('counts a limit as reached by the entries that hold a slot, not by withdrawn ones, and never offers a waiting list', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$eventId, $competition] = cmpBlocksFixture($brand, ['max_entrants' => 3]);
    cmpBlocksEntrants($competition, 2);
    cmpBlocksEntrants($competition, 4, EntrantState::Withdrawn);
    cmpBlocksEntrants($competition, 1, EntrantState::Disqualified);

    $card = (new CompetitionWidgetBlock)->resolve(['competitionId' => $competition->id, 'heading' => null])['competition'];

    expect($card)->toMatchArray(['entrants' => 2, 'maxEntrants' => 3, 'state' => 'open']);

    cmpBlocksEntrants($competition, 1, EntrantState::Incomplete);

    $card = (new CompetitionWidgetBlock)->resolve(['competitionId' => $competition->id, 'heading' => null])['competition'];

    expect($card)->toMatchArray(['entrants' => 3, 'state' => 'full'])
        ->and(array_map(fn (SignupState $state): string => $state->value, SignupState::cases()))
        ->toBe(['upcoming', 'open', 'full', 'closed', 'running', 'finished', 'cancelled'])
        ->and(json_encode($card))->not->toContain('waitlist');
});

it('shows one competition as a widget under its own name or the editor\'s heading', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$eventId, $competition] = cmpBlocksFixture($brand);
    $block = new CompetitionWidgetBlock;

    $props = $block->resolve(['competitionId' => $competition->id, 'heading' => null]);

    expect($props)->toMatchArray(['found' => true, 'heading' => 'Main Cup', 'eventName' => 'SXLan 2027', 'timezone' => 'Europe/Berlin'])
        ->and($props['competition'])->toMatchArray(['name' => 'Main Cup', 'disciplineName' => 'Rocket Cars', 'teamSize' => 2])
        ->and($block->resolve(['competitionId' => $competition->id, 'heading' => ' Der Cup '])['heading'])->toBe('Der Cup');
});

it('counts down to the signup close, and tells a closed signup apart', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$eventId, $competition] = cmpBlocksFixture($brand, ['signup_closes_at' => now()->addDays(2)]);
    $block = new CompetitionSignupCountdownBlock;

    $props = $block->resolve(['competitionId' => $competition->id, 'label' => 'Anmeldeschluss in']);

    expect($props)->toMatchArray(['found' => true, 'label' => 'Anmeldeschluss in', 'eventName' => 'SXLan 2027', 'timezone' => 'Europe/Berlin'])
        ->and($props['competition']['state'])->toBe('open')
        ->and($props['competition']['signupClosesAt'])->toBe($competition->signup_closes_at->toIso8601String());

    $this->travel(3)->days();

    $closed = $block->resolve(['competitionId' => $competition->id, 'label' => null]);

    expect($closed['label'])->toBeNull()
        ->and($closed['competition']['state'])->toBe('closed');
});

it('has no close to count down to when the organizer set none, and says the signup is open', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$eventId, $competition] = cmpBlocksFixture($brand, ['signup_closes_at' => null]);

    $props = (new CompetitionSignupCountdownBlock)->resolve(['competitionId' => $competition->id, 'label' => null]);

    expect($props['competition'])->toMatchArray(['state' => 'open', 'signupClosesAt' => null]);
});

it('renders nothing for a draft, an unknown id or a competition of an event that is not publicly listed', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$eventId, $competition] = cmpBlocksFixture($brand);
    $draft = Competition::factory()->forEvent($eventId)->unpublished()->create(['name' => 'Draft', 'slug' => 'draft']);
    $unlistedEvent = competitionListedEvent($brand->getKey(), 'Invite Only', visibility: 'unlisted');
    $unlisted = Competition::factory()->forEvent($unlistedEvent)->create(['name' => 'Hidden Cup', 'slug' => 'hidden-cup']);
    $announcedEvent = competitionListedEvent($brand->getKey(), 'Next Year', published: false);
    $announced = Competition::factory()->forEvent($announcedEvent)->create(['name' => 'Next Cup', 'slug' => 'next-cup']);
    $widget = new CompetitionWidgetBlock;
    $countdown = new CompetitionSignupCountdownBlock;
    $list = new CompetitionListBlock;

    foreach ([$draft->id, $unlisted->id, $announced->id, (string) Str::ulid(), '', 'not-an-id'] as $id) {
        expect($widget->resolve(['competitionId' => $id])['found'])->toBeFalse()
            ->and($widget->resolve(['competitionId' => $id])['competition'])->toBeNull()
            ->and($countdown->resolve(['competitionId' => $id])['found'])->toBeFalse();
    }

    foreach ([$unlistedEvent, $announcedEvent, (string) Str::ulid(), ''] as $id) {
        expect($list->resolve(['eventId' => $id]))->toMatchArray(['found' => false, 'competitions' => [], 'eventName' => null]);
    }

    // Odd stored shapes are normalised, never thrown on.
    expect($widget->resolve(['competitionId' => ['x'], 'heading' => 7])['found'])->toBeFalse()
        ->and($list->resolve(['eventId' => 12])['found'])->toBeFalse()
        ->and($list->resolve([])['found'])->toBeFalse()
        ->and($widget->resolve([])['found'])->toBeFalse();
});

it('lists an event once it is published and public, and not before, after, or when it turns unlisted', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$eventId, $competition] = cmpBlocksFixture($brand);
    $list = new CompetitionListBlock;

    expect($list->resolve(['eventId' => $eventId])['found'])->toBeTrue();

    event(new EventUnpublished(eventId: $eventId, brandId: $brand->getKey()));
    expect($list->resolve(['eventId' => $eventId])['found'])->toBeFalse();

    event(new EventPublished(eventId: $eventId, brandId: $brand->getKey(), publishedAt: now()->toIso8601String()));
    expect($list->resolve(['eventId' => $eventId])['found'])->toBeTrue();

    event(new EventDetailsUpdated(
        eventId: $eventId,
        brandId: $brand->getKey(),
        slug: 'event-'.strtolower($eventId),
        name: 'SXLan 2027',
        visibility: 'unlisted',
    ));
    expect($list->resolve(['eventId' => $eventId])['found'])->toBeFalse();
});

it('shows another brand nothing of this brand\'s competitions and events', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$eventId, $competition] = cmpBlocksFixture($brand);
    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'cmp-blocks-other']);
    $this->withBrand($other);
    $this->activateModule('competition', $other);

    expect((new CompetitionWidgetBlock)->resolve(['competitionId' => $competition->id])['found'])->toBeFalse()
        ->and((new CompetitionSignupCountdownBlock)->resolve(['competitionId' => $competition->id])['found'])->toBeFalse()
        ->and((new CompetitionListBlock)->resolve(['eventId' => $eventId])['found'])->toBeFalse()
        ->and((new CompetitionParticipantsBlock)->resolve(['competitionId' => $competition->id])['found'])->toBeFalse();
});

it('renders nothing of the blocks on a brand with Competition off', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$eventId, $competition] = cmpBlocksFixture($brand);
    Feature::for($brand)->deactivate(app(ModuleGate::class)->featureName('competition'));

    expect(app(BlockCompositionRenderer::class)->render([
        ['type' => 'competition-list', 'data' => ['eventId' => $eventId, 'heading' => null]],
        ['type' => 'competition-widget', 'data' => ['competitionId' => $competition->id, 'heading' => null]],
        ['type' => 'competition-participants', 'data' => ['competitionId' => $competition->id, 'heading' => null, 'showMembers' => true]],
        ['type' => 'competition-signup-countdown', 'data' => ['competitionId' => $competition->id, 'label' => null]],
    ]))->toBe([]);
});

it('saves blocks naming this brand\'s event and competition and refuses another brand\'s', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$eventId, $competition] = cmpBlocksFixture($brand);
    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'cmp-blocks-save-other']);
    $this->withBrand($other);
    $foreignEvent = competitionListedEvent($other->getKey(), 'Foreign');
    $foreign = Competition::factory()->forEvent($foreignEvent)->create();
    $this->withBrand($brand);
    $page = StaticPage::factory()->create(['title' => 'Turniere', 'slug' => 'turniere']);
    $save = fn (array $blocks): StaticPage => app(SaveStaticPage::class)->handle($page, UpdateStaticPageData::from([
        'title' => 'Turniere',
        'slug' => 'turniere',
        'published' => true,
        'blocks' => $blocks,
    ]));

    $saved = $save([
        ['type' => 'competition-list', 'data' => ['eventId' => $eventId, 'heading' => null]],
        ['type' => 'competition-widget', 'data' => ['competitionId' => $competition->id, 'heading' => 'Cup']],
        ['type' => 'competition-participants', 'data' => ['competitionId' => $competition->id, 'heading' => null, 'showMembers' => false]],
        ['type' => 'competition-signup-countdown', 'data' => ['competitionId' => $competition->id, 'label' => 'Noch']],
    ]);

    expect($saved->refresh()->blocks)->toHaveCount(4);

    expect(fn () => $save([['type' => 'competition-list', 'data' => ['eventId' => $foreignEvent, 'heading' => null]]]))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('blocks.0.data.eventId'));

    foreach (['competition-widget', 'competition-participants', 'competition-signup-countdown'] as $type) {
        expect(fn () => $save([['type' => $type, 'data' => ['competitionId' => $foreign->id]]]))
            ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('blocks.0.data.competitionId'));
    }

    expect(fn () => $save([['type' => 'competition-widget', 'data' => ['competitionId' => $competition->id, 'heading' => str_repeat('x', 121)]]]))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('blocks.0.data.heading'));
});

/**
 * The clock: the shared rendering of a viewer-independent block must flip when
 * a window opens or closes, not when the cache happens to expire (D-PLT-15).
 */
it('keeps a rendering no longer than the next moment a signup window opens or closes', function (): void {
    $this->freezeTime();
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$eventId, $competition] = cmpBlocksFixture($brand, ['signup_opens_at' => now()->addSeconds(30), 'signup_closes_at' => now()->addSeconds(90)]);
    $other = Competition::factory()->forEvent($eventId)->create(['signup_opens_at' => now()->subDay(), 'signup_closes_at' => now()->addSeconds(50), 'slug' => 'other']);
    $reader = app(CompetitionBlockReader::class);
    $list = new CompetitionListBlock;
    $widget = new CompetitionWidgetBlock;
    $countdown = new CompetitionSignupCountdownBlock;

    // The event: the nearest boundary among its competitions (the opening in 30 s).
    expect($list->cacheTtlFor(['eventId' => $eventId], 600))->toBe(30)
        ->and($list->cacheTtlFor(['eventId' => $eventId], 10))->toBe(10)
        ->and($widget->cacheTtlFor(['competitionId' => $competition->id], 600))->toBe(30)
        ->and($countdown->cacheTtlFor(['competitionId' => $other->id], 600))->toBe(50)
        ->and($countdown->cacheTtlFor(['competitionId' => $other->id], 20))->toBe(20);

    $this->travel(31)->seconds();

    // Past the opening, the close is the next boundary.
    expect($list->cacheTtlFor(['eventId' => $eventId], 600))->toBe(19)
        ->and($widget->cacheTtlFor(['competitionId' => $competition->id], 600))->toBe(59);

    $this->travel(100)->seconds();

    // Nothing left to flip: the whole window.
    expect($list->cacheTtlFor(['eventId' => $eventId], 600))->toBe(600)
        ->and($widget->cacheTtlFor(['competitionId' => $competition->id], 60))->toBe(60)
        ->and($reader->ttlFor([], 45))->toBe(45);
});

it('does not time a rendering by a competition that is not running its window on the clock', function (): void {
    $this->freezeTime();
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$eventId, $competition] = cmpBlocksFixture($brand, ['signup_closes_at' => now()->addSeconds(30)]);
    $competition->forceFill(['status' => CompetitionStatus::SignupClosed])->save();
    Competition::factory()->forEvent($eventId)->unpublished()->create(['slug' => 'draft', 'signup_closes_at' => now()->addSeconds(10)]);

    expect((new CompetitionListBlock)->cacheTtlFor(['eventId' => $eventId], 120))->toBe(120)
        ->and((new CompetitionWidgetBlock)->cacheTtlFor(['competitionId' => $competition->id], 120))->toBe(120)
        ->and((new CompetitionWidgetBlock)->cacheTtlFor(['competitionId' => (string) Str::ulid()], 120))->toBe(120)
        ->and((new CompetitionListBlock)->cacheTtlFor(['eventId' => 5], 120))->toBe(120);
});

it('flips the cached blocks from open to closed the moment the signup window closes', function (): void {
    $this->freezeTime();
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$eventId, $competition] = cmpBlocksFixture($brand, ['signup_closes_at' => now()->addSeconds(20)]);
    $renderer = app(BlockCompositionRenderer::class);
    $blocks = [
        ['type' => 'competition-list', 'data' => ['eventId' => $eventId, 'heading' => null]],
        ['type' => 'competition-widget', 'data' => ['competitionId' => $competition->id, 'heading' => null]],
        ['type' => 'competition-signup-countdown', 'data' => ['competitionId' => $competition->id, 'label' => null]],
    ];
    $states = function () use ($renderer, $brand, $blocks): array {
        $rendered = $renderer->renderCached($brand->getKey(), $blocks);

        return [
            $rendered[0]['props']['competitions'][0]['state'],
            $rendered[1]['props']['competition']['state'],
            $rendered[2]['props']['competition']['state'],
        ];
    };

    expect($states())->toBe(['open', 'open', 'open']);

    $this->travel(10)->seconds();
    expect($states())->toBe(['open', 'open', 'open']);

    $this->travel(15)->seconds();
    expect($states())->toBe(['closed', 'closed', 'closed']);
});

it('flips the cached blocks to open when the signup window opens', function (): void {
    $this->freezeTime();
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$eventId, $competition] = cmpBlocksFixture($brand, ['signup_opens_at' => now()->addSeconds(20)]);
    $renderer = app(BlockCompositionRenderer::class);
    $blocks = [['type' => 'competition-widget', 'data' => ['competitionId' => $competition->id, 'heading' => null]]];
    $state = fn (): string => $renderer->renderCached($brand->getKey(), $blocks)[0]['props']['competition']['state'];

    expect($state())->toBe('upcoming');

    $this->travel(25)->seconds();

    expect($state())->toBe('open');
});

/**
 * The same flip through the guest page cache (D-PLT-15): the page holding the
 * block is kept fresh no longer than the block, so a guest sees "closed" at
 * the close rather than up to a page TTL later.
 */
it('flips a page holding the countdown for guests served from the page cache once the signup closes', function (): void {
    $this->freezeTime();
    config([
        'cache.stores.cmp-blocks-page-cache' => ['driver' => 'array', 'serialize' => true],
        'cache.brand_store' => 'cmp-blocks-page-cache',
        'platform.page_cache.enabled' => true,
    ]);
    app()->forgetScopedInstances();
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$eventId, $competition] = cmpBlocksFixture($brand, ['signup_closes_at' => now()->addSeconds(20)]);
    StaticPage::factory()->published()->create([
        'slug' => 'turniere',
        'blocks' => [['type' => 'competition-signup-countdown', 'data' => ['competitionId' => $competition->id, 'label' => null]]],
    ]);

    $this->get('/pages/turniere')
        ->assertHeader('X-Page-Cache', 'miss')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('blocks.0.key', 'competition-signup-countdown')
            ->where('blocks.0.component', 'competition/blocks/CompetitionCountdownBlock')
            ->where('blocks.0.props.competition.state', 'open'));

    $this->travel(10)->seconds();
    app()->forgetScopedInstances();
    $this->get('/pages/turniere')->assertHeader('X-Page-Cache', 'hit');

    $this->travel(15)->seconds();
    app()->forgetScopedInstances();
    $this->get('/pages/turniere')
        ->assertHeader('X-Page-Cache', 'miss')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('blocks.0.props.competition.state', 'closed'));
});

it('serves every viewer the same rendering, signed in or not, with no trace of who is looking', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$eventId, $competition] = cmpBlocksFixture($brand);
    cmpBlocksEntrants($competition, 2);
    StaticPage::factory()->published()->create([
        'slug' => 'turniere',
        'blocks' => [
            ['type' => 'competition-list', 'data' => ['eventId' => $eventId, 'heading' => null]],
            ['type' => 'competition-widget', 'data' => ['competitionId' => $competition->id, 'heading' => null]],
            ['type' => 'competition-signup-countdown', 'data' => ['competitionId' => $competition->id, 'label' => null]],
            ['type' => 'competition-participants', 'data' => ['competitionId' => $competition->id, 'heading' => null, 'showMembers' => true]],
        ],
    ]);

    $asGuest = $this->get('/pages/turniere')->assertOk()->inertiaProps('blocks');
    $viewer = User::factory()->create();
    $asUser = $this->actingAs($viewer)->get('/pages/turniere')->assertOk()->inertiaProps('blocks');

    expect($asUser)->toBe($asGuest)
        ->and(array_column($asGuest, 'key'))->toBe(['competition-list', 'competition-widget', 'competition-signup-countdown', 'competition-participants'])
        ->and(json_encode($asGuest))->not->toContain($viewer->getKey());
});
