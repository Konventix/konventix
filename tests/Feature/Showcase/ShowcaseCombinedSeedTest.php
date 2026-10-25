<?php

declare(strict_types=1);

use Database\Seeders\Demo\Showcase\ShowcaseSeeder;
use Illuminate\Support\Facades\Storage;
use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Event\Models\Event;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\BrandDomain;
use Konventix\Platform\Models\Operator;

/*
 * `konventix:seed --default --showcase` (decision log Round 19): a local
 * instance holding both the default demo set and the showcase brand, in one
 * invocation. No shared seed: the one test needs a database without one and
 * runs the whole command itself. The default set alone is most of its
 * time, so the showcase's six slices are stubbed and the invoice PDFs faked
 * (`fakeShowcaseDocumentsForTest()`); the slices next to another brand's
 * rows are ShowcaseIntegrationTest's.
 */
beforeEach(function (): void {
    Storage::fake(mediaDiskNameForTest());
    fakeShowcaseDocumentsForTest();
    stubShowcaseSlicesForTest(ShowcaseSeeder::SLICES);
});

it('seeds the default set and the showcase brand on one database', function () {
    // A local database holds the dev operator alone. The base TestCase's
    // brand brings an operator of its own and answers on localhost, which
    // the dev brand needs, and the showcase refuses two operators.
    BrandDomain::query()->delete();
    Brand::query()->delete();
    Operator::query()->delete();

    [$exitCode, $output] = runShowcaseSeedForTest(['--default' => true]);

    $demo = Brand::query()->where('slug', 'demo')->first();

    expect($exitCode)->toBe(0, $output)
        ->and(showcaseSkipNotesForTest($output))->toBe([])
        ->and(Operator::query()->pluck('name')->all())->toBe(['Konventix Dev Operator'])
        ->and(Brand::query()->whereIn('slug', ['dev', 'sxlan', 'xpertise', 'nordcon'])->count())->toBe(4)
        ->and(User::query()->where('email', 'admin@konventix.test')->exists())->toBeTrue()
        ->and($demo?->operator_id)->toBe(Operator::query()->value('id'))
        ->and(Event::withoutBrandScope()->where('brand_id', $demo?->getKey())->count())->toBe(7)
        ->and(Event::withoutBrandScope()->where('brand_id', $demo?->getKey())->where('state', EventLifecycleState::Running)->count())->toBe(1)
        ->and($output)->toMatch('/Persona password for all seven personas \\(shown only now\\): [A-Za-z0-9]{16}/')
        ->and($output)->toContain('Log in as admin@konventix.test');
});
