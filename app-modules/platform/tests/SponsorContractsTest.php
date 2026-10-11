<?php

declare(strict_types=1);

use Konventix\Platform\Data\SponsorUsageLineData;
use Konventix\Platform\Sponsors\NoSponsorDisplay;
use Konventix\Platform\Sponsors\SponsorUsage;
use Konventix\Platform\Sponsors\SponsorUsageCounter;

/**
 * Competition sponsors and prizes design D-CSP-04 and D-CSP-08: Platform
 * owns the two contracts a module uses to show a sponsor it never reads
 * and to keep that sponsor from being deleted while it still names it.
 */
it('shows nothing when no module displays sponsors', function (): void {
    $display = new NoSponsorDisplay;

    expect($display->choices('brand'))->toBe([])
        ->and($display->forIds('brand', 'event', ['sponsor'], now()))->toBe([])
        ->and($display->forCompetitions('brand', 'event', ['c1', 'c2'], now()))->toBe(['c1' => [], 'c2' => []]);
});

it('adds up every counter and keeps one line per counter', function (): void {
    $counter = static fn (string $label, int $count): SponsorUsageCounter => new class($label, $count) implements SponsorUsageCounter
    {
        public function __construct(private readonly string $text, private readonly int $amount) {}

        public function label(): string
        {
            return $this->text;
        }

        public function count(string $brandId, string $sponsorId): int
        {
            return $sponsorId === 'named' ? $this->amount : 0;
        }
    };

    $usage = new SponsorUsage([$counter('A :count', 2), $counter('B :count', 3)]);

    expect($usage->total('brand', 'named'))->toBe(5)
        ->and($usage->total('brand', 'other'))->toBe(0)
        ->and(array_map(static fn (SponsorUsageLineData $line): array => [$line->label, $line->count], $usage->lines('brand', 'named')))
        ->toBe([['A :count', 2], ['B :count', 3]])
        ->and((new SponsorUsage([]))->total('brand', 'named'))->toBe(0);
});

it('collects the counters a module tags in the container', function (): void {
    $baseline = app(SponsorUsage::class)->total('brand', 'sponsor');

    app()->bind('sponsor-contracts-test.counter', static fn (): SponsorUsageCounter => new class implements SponsorUsageCounter
    {
        public function label(): string
        {
            return 'Test :count';
        }

        public function count(string $brandId, string $sponsorId): int
        {
            return 4;
        }
    });
    app()->tag(['sponsor-contracts-test.counter'], SponsorUsage::TAG);
    app()->forgetScopedInstances();

    expect(app(SponsorUsage::class)->total('brand', 'sponsor'))->toBe($baseline + 4)
        ->and(collect(app(SponsorUsage::class)->lines('brand', 'sponsor'))->pluck('label')->all())->toContain('Test :count');
});
