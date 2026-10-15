<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Konventix\Identity\Models\User;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Slots\SlotRegistry;
use Laravel\Pennant\Feature;

/**
 * ADR-0003: registration is unconditional; activation is a request-time gate
 * per brand, enforced at four points — routes, navigation, UI slots, listeners.
 */
it('treats kernel and core modules as always active', function (string $module): void {
    // `support` joined this list with ADR-0063: the report channel is
    // kernel-style, because `ModuleGate::isActive()` reads the console's
    // "no brand" as inactive and the launcher has to be there too.
    $gate = app(ModuleGate::class);

    expect($gate->isGateable($module))->toBeFalse()
        ->and($gate->isActive($module))->toBeTrue();
})->with(['platform', 'identity', 'event', 'compliance', 'messaging', 'registration', 'admission', 'commerce', 'content', 'support']);

it('treats the third tier as gateable and off until a brand opts in', function (string $module): void {
    $brand = Brand::factory()->create();
    app(BrandContext::class)->set($brand);

    $gate = app(ModuleGate::class);

    expect($gate->isGateable($module))->toBeTrue()
        ->and($gate->isActive($module))->toBeFalse();

    Feature::for($brand)->activate($gate->featureName($module));

    expect($gate->isActive($module))->toBeTrue();
})->with(['staffing', 'resources', 'competition', 'game-ops', 'agenda', 'community', 'sponsoring', 'newsletter', 'extensibility']);

it('activates a module for one brand without activating it for another', function (): void {
    $enabled = Brand::factory()->create();
    $disabled = Brand::factory()->create();
    $gate = app(ModuleGate::class);
    $context = app(BrandContext::class);

    Feature::for($enabled)->activate($gate->featureName('staffing'));

    $context->set($enabled);
    expect($gate->isActive('staffing'))->toBeTrue();

    $context->set($disabled);
    expect($gate->isActive('staffing'))->toBeFalse();
});

it('reports a gateable module as inactive when no brand is resolved', function (): void {
    app(BrandContext::class)->forget();

    expect(app(ModuleGate::class)->isActive('staffing'))->toBeFalse();
});

it('discovers every installed module without a central list', function (): void {
    expect(app(ModuleGate::class)->gateableModuleNames())
        ->toHaveCount(11)
        ->toContain('game-ops')
        ->toContain('gallery')
        ->toContain('faq')
        // Eleven, not twelve: Support stopped being gateable with ADR-0063.
        ->not->toContain('support');
});

it('404s a route in a module the brand has not activated', function (): void {
    $brand = Brand::factory()->create()->refresh();
    $brand->domains()->create(['host' => 'gated.test', 'is_primary' => true]);

    Route::middleware(['web', 'ensure-module:staffing'])
        ->get('/gate-probe', fn (): string => 'reached');

    // The brand comes from the request host — ResolveBrand fronts the `web`
    // group, so the gate must resolve against gated.test's brand.
    $this->get('http://gated.test/gate-probe')->assertNotFound();

    Feature::for($brand)->activate(app(ModuleGate::class)->featureName('staffing'));

    $this->get('http://gated.test/gate-probe')->assertOk()->assertSee('reached');
});

it('hides navigation entries for inactive modules', function (): void {
    $brand = Brand::factory()->create();
    app(BrandContext::class)->set($brand);

    $registry = app(NavigationRegistry::class);
    $registry->add(
        new NavigationItem(module: 'staffing', label: 'Shifts', url: '/shifts'),
        new NavigationItem(module: 'identity', label: 'Profile', url: '/settings/profile'),
    );

    // Narrowed to the two entries under test: the brand area carries real
    // registrations of its own now (the topbar's navigation), and this test
    // is about gating rather than about everything in the registry.
    $underTest = fn (): array => $registry->visible()
        ->pluck('label')
        ->intersect(['Shifts', 'Profile'])
        ->values()
        ->all();

    expect($underTest())->toBe(['Profile']);

    Feature::for($brand)->activate(app(ModuleGate::class)->featureName('staffing'));

    expect($underTest())->toEqualCanonicalizing(['Profile', 'Shifts']);
});

it('hides UI slot contributions for inactive modules', function (): void {
    $brand = Brand::factory()->create();
    app(BrandContext::class)->set($brand);

    $slots = app(SlotRegistry::class);
    $slots->add('event.sidebar', 'staffing', 'ShiftSummary');
    $slots->add('event.sidebar', 'content', 'LatestNews');

    expect($slots->for('event.sidebar')->pluck('component')->all())->toBe(['LatestNews']);

    Feature::for($brand)->activate(app(ModuleGate::class)->featureName('staffing'));

    expect($slots->for('event.sidebar')->pluck('component')->all())
        ->toEqualCanonicalizing(['LatestNews', 'ShiftSummary']);
});

/**
 * A public page's slot contributions have to be *in* the first paint, so a
 * contributing module hands over a closure instead of a literal prop-bag and
 * the rendering controller resolves it with that page's context.
 */
it('resolves a closure prop-bag against the render context', function (): void {
    $brand = Brand::factory()->create();
    app(BrandContext::class)->set($brand);

    $slots = app(SlotRegistry::class);
    $slots->add(
        slot: 'test.props.slot',
        module: 'content',
        component: 'LatestNews',
        props: static fn (array $context): array => ['for' => $context['eventId']],
    );

    expect($slots->for('test.props.slot', ['eventId' => 'evt-1'])->first()['props'])
        ->toBe(['for' => 'evt-1']);
});

it('leaves a literal prop-bag exactly as it was registered', function (): void {
    $brand = Brand::factory()->create();
    app(BrandContext::class)->set($brand);

    $slots = app(SlotRegistry::class);
    $slots->add('test.props.slot', 'content', 'LatestNews', ['limit' => 3]);

    expect($slots->for('test.props.slot', ['eventId' => 'evt-1'])->first()['props'])
        ->toBe(['limit' => 3]);
});

/**
 * The closure is the expensive half of a contribution — it queries. An
 * inactive module's must never run at all, which is why resolution happens
 * after the activation filter rather than alongside it.
 */
it('never runs an inactive module\'s closure', function (): void {
    $brand = Brand::factory()->create();
    app(BrandContext::class)->set($brand);

    $ran = false;

    $slots = app(SlotRegistry::class);
    $slots->add(
        slot: 'test.props.slot',
        module: 'staffing',
        component: 'ShiftSummary',
        props: static function (array $context) use (&$ran): array {
            $ran = true;

            return [];
        },
    );

    $slots->for('test.props.slot', ['eventId' => 'evt-1'])->all();

    expect($ran)->toBeFalse();

    Feature::for($brand)->activate(app(ModuleGate::class)->featureName('staffing'));

    $slots->for('test.props.slot', ['eventId' => 'evt-1'])->all();

    expect($ran)->toBeTrue();
});

/**
 * Webhooks, the scheduler and console requests on the operator host run with
 * no brand in context, but their event payloads name one. The gate has to
 * answer for that id without anyone setting the ambient brand first.
 */
it('answers for an explicit brand id while no brand is in context', function (): void {
    app(BrandContext::class)->forget();

    $brand = Brand::factory()->create();
    $gate = app(ModuleGate::class);

    expect($gate->isActiveForBrand('resources', $brand->getKey()))->toBeFalse();

    Feature::for($brand)->activate($gate->featureName('resources'));

    expect($gate->isActiveForBrand('resources', $brand->getKey()))->toBeTrue()
        // The ambient answer is still "no brand, so no": the explicit form
        // never leaks into the context.
        ->and($gate->isActive('resources'))->toBeFalse()
        ->and(app(BrandContext::class)->current())->toBeNull();
});

it('answers per brand id, not for the brand in context', function (): void {
    $enabled = Brand::factory()->create();
    $disabled = Brand::factory()->create();
    $gate = app(ModuleGate::class);

    Feature::for($enabled)->activate($gate->featureName('resources'));
    app(BrandContext::class)->set($enabled);

    expect($gate->isActiveForBrand('resources', $disabled->getKey()))->toBeFalse()
        ->and($gate->isActiveForBrand('resources', $enabled->getKey()))->toBeTrue();
});

it('treats an unknown brand id as inactive and a kernel module as always active', function (): void {
    $gate = app(ModuleGate::class);
    $unknown = (string) Str::ulid();

    expect($gate->isActiveForBrand('resources', $unknown))->toBeFalse()
        ->and($gate->isActiveForBrand('event', $unknown))->toBeTrue();
});

it('loads a brand once per request when asked for its modules repeatedly', function (): void {
    $brand = Brand::factory()->create();
    $gate = app(ModuleGate::class);
    $queries = 0;
    DB::listen(function ($query) use (&$queries): void {
        if (str_contains($query->sql, 'from "brands"')) {
            $queries++;
        }
    });

    foreach (['resources', 'resources', 'resources'] as $module) {
        $gate->isActiveForBrand($module, $brand->getKey());
    }

    expect($queries)->toBe(1);
});

/**
 * A page asks for the same slot from its controller and again for a shared
 * prop; the closure is the expensive half, so within one request it runs once
 * per (slot, context, brand, viewer).
 */
function countingSlot(SlotRegistry $slots, string $slot, int &$runs): void
{
    $slots->add(
        slot: $slot,
        module: 'content',
        component: 'LatestNews',
        props: static function (array $context) use (&$runs): array {
            $runs++;

            return ['viewer' => auth()->id(), 'eventId' => $context['eventId'] ?? null];
        },
    );
}

it('resolves a slot contribution once per request for the same arguments', function (): void {
    app(BrandContext::class)->set(Brand::factory()->create());
    $runs = 0;
    $slots = app(SlotRegistry::class);
    countingSlot($slots, 'test.memo.once', $runs);

    $first = $slots->for('test.memo.once', ['eventId' => 'evt-1'])->all();
    $second = $slots->for('test.memo.once', ['eventId' => 'evt-1'])->all();

    expect($runs)->toBe(1)->and($second)->toBe($first);
});

it('resolves a slot contribution separately for different arguments', function (): void {
    app(BrandContext::class)->set(Brand::factory()->create());
    $runs = 0;
    $slots = app(SlotRegistry::class);
    countingSlot($slots, 'test.memo.args', $runs);

    $one = $slots->for('test.memo.args', ['eventId' => 'evt-1'])->first();
    $two = $slots->for('test.memo.args', ['eventId' => 'evt-2'])->first();
    $none = $slots->for('test.memo.args')->first();

    expect($runs)->toBe(3)
        ->and($one['props']['eventId'])->toBe('evt-1')
        ->and($two['props']['eventId'])->toBe('evt-2')
        ->and($none['props']['eventId'])->toBeNull();
});

it('resolves a slot contribution again in the next request', function (): void {
    app(BrandContext::class)->set(Brand::factory()->create());
    $runs = 0;
    $slots = app(SlotRegistry::class);
    countingSlot($slots, 'test.memo.next', $runs);

    $slots->for('test.memo.next', ['eventId' => 'evt-1'])->all();
    app()->forgetScopedInstances();
    app(BrandContext::class)->set(Brand::query()->first());
    $slots->for('test.memo.next', ['eventId' => 'evt-1'])->all();

    expect($runs)->toBe(2);
});

it('keeps the viewer and the brand in the memo key', function (): void {
    $brand = Brand::factory()->create();
    app(BrandContext::class)->set($brand);
    $runs = 0;
    $slots = app(SlotRegistry::class);
    countingSlot($slots, 'test.memo.viewer', $runs);

    $anna = User::factory()->create();
    $ben = User::factory()->create();

    $this->actingAs($anna);
    $forAnna = $slots->for('test.memo.viewer')->first()['props']['viewer'];
    $this->actingAs($ben);
    $forBen = $slots->for('test.memo.viewer')->first()['props']['viewer'];

    app(BrandContext::class)->set(Brand::factory()->create());
    $slots->for('test.memo.viewer')->all();

    expect($forAnna)->toBe($anna->getAuthIdentifier())
        ->and($forBen)->toBe($ben->getAuthIdentifier())
        ->and($runs)->toBe(3);
});

it('does not memoise a context it cannot key', function (): void {
    app(BrandContext::class)->set(Brand::factory()->create());
    $runs = 0;
    $slots = app(SlotRegistry::class);
    countingSlot($slots, 'test.memo.object', $runs);

    $slots->for('test.memo.object', ['user' => new stdClass])->all();
    $slots->for('test.memo.object', ['user' => new stdClass])->all();

    expect($runs)->toBe(2);
});

it('resolves a context that cannot be encoded without memoising it', function (): void {
    app(BrandContext::class)->set(Brand::factory()->create());
    $runs = 0;
    $slots = app(SlotRegistry::class);
    countingSlot($slots, 'test.memo.badutf8', $runs);

    $slots->for('test.memo.badutf8', ['eventId' => "bad\xB1utf8"])->all();
    $slots->for('test.memo.badutf8', ['eventId' => "bad\xB1utf8"])->all();

    expect($runs)->toBe(2);
});

it('keeps the locale in the memo key', function (): void {
    app(BrandContext::class)->set(Brand::factory()->create());
    $runs = 0;
    $slots = app(SlotRegistry::class);
    countingSlot($slots, 'test.memo.locale', $runs);

    $original = app()->getLocale();
    $slots->for('test.memo.locale', ['eventId' => 'evt-1'])->all();
    app()->setLocale($original === 'de' ? 'en' : 'de');
    $slots->for('test.memo.locale', ['eventId' => 'evt-1'])->all();
    app()->setLocale($original);

    expect($runs)->toBe(2);
});
