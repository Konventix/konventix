<?php

declare(strict_types=1);

use Database\Seeders\Demo\DemoEventSeeder;
use Database\Seeders\Demo\DemoPlatformSeeder;
use Illuminate\Support\Facades\Event as EventFacade;
use Illuminate\Support\Facades\Storage;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Event\Actions\ConcludeEvent;
use Konventix\Event\Actions\CreateEvent;
use Konventix\Event\Actions\PublishEvent;
use Konventix\Event\Actions\StartEvent;
use Konventix\Event\Models\Event as EventModel;
use Konventix\Platform\Actions\CreateCatalogueTheme;
use Konventix\Platform\Actions\UpdateBrandThemeSettings;
use Konventix\Platform\Actions\UpdateCatalogueTheme;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Data\BrandThemeSettingsData;
use Konventix\Platform\Data\CatalogueThemeData;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Theming\ContrastRatio;
use Konventix\Platform\Theming\TokenCatalog;
use Konventix\Registration\Models\RegistrationType;

/*
 * The demo-seed tests that cannot share one seed (#585). The settlement chain
 * counts its orders against six registrations and one event and re-runs the
 * seed to prove it idempotent; the actor test listens while the seed runs;
 * the two theme tests need a database the seed has not touched. Everything
 * that only reads a seeded instance lives in SeedDemoDataCommandTest and
 * SeedDemoDataSlicesTest, one seed per file.
 */
// The seed writes real files through StoreMediaUpload; without a fake disk
// every run of this suite litters the configured media storage. Faked by the
// deployment's configured name rather than 'media' literally: a checkout that
// points MEDIA_DISK at S3 must still be tested against the disk uploads
// actually land on.
beforeEach(function (): void {
    Storage::fake(mediaDiskNameForTest());
});

/**
 * The demo seed's commerce slice runs through the real settlement chain
 * (ADR-0006): a priced Supporter registration must yield an order and an
 * invoice, and the alternating manual payment must leave both paid and
 * pending orders behind. The archetype's invoice-settled trade type — Sponsor
 * at a LAN — adds its own orders on top, and one paid order carries a credit
 * note.
 */
it('seeds orders, invoices and payments through the settlement chain', function () {
    releaseLocalhostForTest();

    seedDemoDataForTest($this, registrations: 6);

    $brand = seededDemoBrandForTest();
    expect($brand)->not->toBeNull()
        ->and($brand->operator_id)->not->toBeNull();

    // 6 registrations / 3 = 2 supporters (index 0 paid, index 1 pending),
    // plus 2 invoice-settled sponsors, plus the five paid drinks pre-orders
    // of F5c/F5d (pickup orders with their codes, one at each step).
    $orders = Order::withoutBrandScope()->where('brand_id', $brand->getKey())->get();
    expect($orders)->toHaveCount(9)
        ->and($orders->where('status', OrderStatus::Paid))->toHaveCount(6)
        ->and($orders->where('status', OrderStatus::Pending))->toHaveCount(3);

    $invoices = Invoice::withoutBrandScope()->where('brand_id', $brand->getKey())->get();
    expect($invoices)->toHaveCount(9)
        ->and($invoices->first()->invoice_number)->toStartWith('SXLAN-');

    // The paid one is corrected by a credit note (ADR-0031), and one open
    // receivable was back-dated and dunned.
    expect(CreditNote::withoutBrandScope()->where('brand_id', $brand->getKey())->count())->toBe(1)
        ->and($invoices->where('dunning_level', '>', 0))->not->toBeEmpty();

    // Both settlement-account states, so connect/disconnect is demonstrable.
    $accounts = SettlementAccount::withoutBrandScope()->where('brand_id', $brand->getKey())->get();
    expect($accounts)->toHaveCount(2)
        ->and($accounts->whereNotNull('disconnected_at'))->toHaveCount(1);

    // Re-running must not double-submit: commerce seeding is idempotent on
    // the Supporter type's existence, like events are on their slug.
    seedDemoDataForTest($this, registrations: 6);

    expect(Order::withoutBrandScope()->where('brand_id', $brand->getKey())->count())->toBe(9)
        ->and(RegistrationType::withoutBrandScope()
            ->where('brand_id', $brand->getKey())
            ->where('name', 'Supporter')
            ->count())->toBe(1);
});

/**
 * ADR-0015 step 3 (addendum §3.3): the demo seeder runs the Event lifecycle
 * Actions as the named `event:demo-seed` system actor, through the
 * dispatcher, and no longer holds the Actions itself.
 */
it('seeds the event lifecycle as the named event:demo-seed actor', function () {
    releaseLocalhostForTest();

    $actors = new ArrayObject;
    EventFacade::listen('eloquent.saved: '.EventModel::class, function () use ($actors): void {
        $actors->append(app(ActorContext::class)->current()?->id);
    });

    seedDemoDataForTest($this, registrations: 6, events: 2);

    $injected = array_map(
        fn (ReflectionParameter $parameter): string => (string) $parameter->getType(),
        (new ReflectionClass(DemoEventSeeder::class))->getConstructor()->getParameters(),
    );

    expect($actors->getArrayCopy())->toContain('event:demo-seed')
        ->and($injected)->not->toContain(CreateEvent::class)
        ->and($injected)->not->toContain(PublishEvent::class)
        ->and($injected)->not->toContain(StartEvent::class)
        ->and($injected)->not->toContain(ConcludeEvent::class);
});

/**
 * #313: "Retro 90s" renders as one palette in both schemes. Its light
 * overrides win in dark mode (`html:root` beats `.dark`, Resolved 9), so the
 * effective dark map is dark defaults, then light tokens, then dark tokens.
 */
it('seeds a Retro 90s whose effective palettes pass every contrast pair', function () {
    $document = DemoPlatformSeeder::retroNineties()->toDocument();

    $light = $document->tokens + TokenCatalog::lightDefaults();
    $dark = $document->darkTokens + $document->tokens + TokenCatalog::darkDefaults();

    foreach (['light' => $light, 'dark' => $dark] as $mode => $map) {
        foreach (TokenCatalog::contrastPairs() as $pair) {
            expect(ContrastRatio::ratio($map[$pair['text']], $map[$pair['surface']]))
                ->toBeGreaterThanOrEqual($pair['minimum'], "{$mode}: {$pair['text']} on {$pair['surface']}");
        }
    }

    // The tokens a light-only theme leaves alone must not fall back to dark defaults.
    expect($dark['ring'])->toBe(TokenCatalog::lightDefaults()['ring'])
        ->and($dark['danger'])->toBe(TokenCatalog::lightDefaults()['danger'])
        ->and($dark['surface'])->toBe($light['surface']);
});

it('seeds the theme catalogue idempotently, repairs a stale Retro and keeps the default', function () {
    $brand = Brand::factory()->create(['slug' => 'sxlan']);
    $own = app(CreateCatalogueTheme::class)->handle(CatalogueThemeData::validateAndCreate([
        'name' => 'Pixelart',
        'tokens' => ['accent' => 'hsl(240 100% 25%)', 'on-accent' => 'hsl(0 0% 100%)'],
        'darkTokens' => [],
    ]), null);
    app(UpdateBrandThemeSettings::class)->handle($brand, new BrandThemeSettingsData(
        defaultThemeId: (string) $own->getKey(),
        offeredThemeIds: [(string) $own->getKey()],
    ));

    $seeder = app(DemoPlatformSeeder::class);
    $seeder->seedThemeCatalogue(collect([$brand->fresh()]));

    // A stale row, as dev has it from before the palette fix.
    $retro = Theme::query()->catalogue()->where('name', 'Retro 90s')->sole();
    app(UpdateCatalogueTheme::class)->handle($retro, CatalogueThemeData::validateAndCreate([
        'name' => 'Retro 90s',
        'tokens' => ['accent' => 'hsl(240 100% 25%)', 'on-accent' => 'hsl(0 0% 100%)'],
        'darkTokens' => [],
    ]));

    $seeder->seedThemeCatalogue(collect([$brand->fresh()]));

    $retro = Theme::query()->catalogue()->where('name', 'Retro 90s')->sole();
    $fresh = $brand->fresh();

    expect(Theme::query()->catalogue()->where('name', 'Retro 90s')->count())->toBe(1)
        ->and($retro->document->toArray())->toBe(DemoPlatformSeeder::retroNineties()->toDocument()->toArray())
        // Offered once, appended after the existing offer.
        ->and($fresh->offeredThemeIds())->toBe([(string) $own->getKey(), (string) $retro->getKey()])
        ->and($fresh->default_theme_id)->toBe((string) $own->getKey());
});
