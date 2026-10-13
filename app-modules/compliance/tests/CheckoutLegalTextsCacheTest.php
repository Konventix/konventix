<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Konventix\Compliance\Bindings\BindingContext;
use Konventix\Compliance\Models\Policy;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Compliance\Support\CheckoutLegalTexts;
use Konventix\Compliance\Support\ConsentContribution;
use Konventix\Compliance\Support\PolicyCacheTtl;
use Konventix\Identity\Models\User;

/**
 * A3 (spec 0.24.2, principle 7): the brand-wide assembly of the checkout's
 * legal texts is cached, the user's consent state is not, and a newly
 * published or newly effective text applies on the next request.
 * Helper names prefixed `legalCache*`.
 */
beforeEach(function (): void {
    config([
        'cache.stores.legal-cache-test' => ['driver' => 'array', 'serialize' => true],
        'cache.brand_store' => 'legal-cache-test',
    ]);
    app()->forgetScopedInstances();
});

function legalCacheNextRequest(): void
{
    app()->forgetScopedInstances();
}

/** @return list<string> */
function legalCachePolicyQueries(Closure $work): array
{
    return array_values(array_filter(
        queryBudgetQueries($work),
        fn (string $sql): bool => str_contains($sql, '"policies"') || str_contains($sql, '"policy_versions"') || str_contains($sql, '"policy_bindings"'),
    ));
}

it('assembles the checkout texts once and serves the next request from the cache', function (): void {
    $brand = $this->withBrand();
    $policy = Policy::factory()->create(['slug' => 'terms', 'name' => 'Terms']);
    PolicyVersion::factory()->for($policy)->published()->create();
    $context = BindingContext::forBrand($brand->getKey());

    $first = app(ConsentContribution::class)->propsFor($context, null);

    legalCacheNextRequest();
    $queries = legalCachePolicyQueries(fn () => expect(app(ConsentContribution::class)->propsFor($context, null))->toBe($first));

    expect($first['policies'][0]['slug'])->toBe('terms')->and($queries)->toBe([]);
});

it('asks the database no more for four repeats in one request than for one', function (): void {
    $brand = $this->withBrand();
    $policy = Policy::factory()->create(['slug' => 'terms']);
    PolicyVersion::factory()->for($policy)->published()->create();
    $context = BindingContext::forBrand($brand->getKey());

    $once = legalCachePolicyQueries(fn () => app(ConsentContribution::class)->propsFor($context, null));

    Cache::store('legal-cache-test')->flush();
    legalCacheNextRequest();
    $four = legalCachePolicyQueries(function () use ($context): void {
        for ($i = 0; $i < 4; $i++) {
            app(ConsentContribution::class)->propsFor($context, null);
        }
    });

    expect(count($four))->toBe(count($once));
});

it('shows a version published after the first read on the next request', function (): void {
    $brand = $this->withBrand();
    $policy = Policy::factory()->create(['slug' => 'terms', 'name' => 'Terms']);
    PolicyVersion::factory()->for($policy)->published()->create(['version' => '1']);
    $context = BindingContext::forBrand($brand->getKey());

    expect(app(ConsentContribution::class)->propsFor($context, null)['policies'])->toHaveCount(1);

    $second = Policy::factory()->create(['slug' => 'withdrawal', 'name' => 'Withdrawal']);
    PolicyVersion::factory()->for($second)->published()->create();
    legalCacheNextRequest();

    expect(array_column(app(ConsentContribution::class)->propsFor($context, null)['policies'], 'slug'))->toBe(['terms', 'withdrawal']);
});

it('applies an operator-wide text published for a brand that inherits it', function (): void {
    $brand = $this->withBrand();
    $context = BindingContext::forBrand($brand->getKey());

    expect(app(ConsentContribution::class)->propsFor($context, null)['policies'])->toBe([]);

    $operatorWide = Policy::factory()->create(['slug' => 'terms', 'brand_id' => null]);
    PolicyVersion::factory()->for($operatorWide)->published()->create();
    legalCacheNextRequest();

    expect(app(ConsentContribution::class)->propsFor($context, null)['policies'])->toHaveCount(1);
});

it('lets a version that becomes effective later apply without any write', function (): void {
    $brand = $this->withBrand();
    $policy = Policy::factory()->create(['slug' => 'terms']);
    PolicyVersion::factory()->for($policy)->published()->create(['version' => '2', 'effective_at' => now()->addMinutes(5)]);

    expect(PolicyCacheTtl::untilNextEffective((string) $brand->getKey()))->toBeLessThanOrEqual(300);
    expect((new CheckoutLegalTexts)->forBrand((string) $brand->getKey()))->toBe([]);

    Carbon::setTestNow(now()->addMinutes(6));
    legalCacheNextRequest();

    expect((new CheckoutLegalTexts)->forBrand((string) $brand->getKey())[0]['version'])->toBe('2');

    Carbon::setTestNow();
});

it('never caches who has consented', function (): void {
    $brand = $this->withBrand();
    $user = User::factory()->create();
    $policy = Policy::factory()->create(['slug' => 'terms']);
    PolicyVersion::factory()->for($policy)->published()->create();
    $context = BindingContext::forBrand($brand->getKey());

    $anonymous = app(ConsentContribution::class)->propsFor($context, null);
    legalCacheNextRequest();
    $forUser = app(ConsentContribution::class)->propsFor($context, (string) $user->getKey());

    expect($anonymous['outstandingUrl'])->toBeNull()
        ->and($forUser['policies'])->toBe($anonymous['policies'])
        ->and($forUser)->toHaveKey('outstandingUrl');
});

it('takes the cache lifetime before it assembles, so a version going live in between only shortens it', function (): void {
    $brand = $this->withBrand();
    $policy = Policy::factory()->create(['slug' => 'terms']);
    PolicyVersion::factory()->for($policy)->published()->create(['effective_at' => now()->subDay()]);

    $queries = queryBudgetQueries(fn () => (new CheckoutLegalTexts)->forBrand((string) $brand->getKey()));
    $policyQueries = array_values(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'policy_versions') || str_contains($sql, '"policies"')));

    // The TTL probe (versions not yet effective: `effective_at" >`) is the first policy read.
    expect($policyQueries[0])->toContain('"effective_at" >');
});

it('treats the latest effective published version as the current one', function (): void {
    $brand = $this->withBrand();
    $policy = Policy::factory()->create(['slug' => 'terms']);
    PolicyVersion::factory()->for($policy)->published()->create(['version' => '2', 'effective_at' => now()->subDay()]);
    PolicyVersion::factory()->for($policy)->published()->create(['version' => '1', 'effective_at' => now()->subWeek()]);
    PolicyVersion::factory()->for($policy)->published()->create(['version' => '3', 'effective_at' => now()->subHour()]);

    expect($policy->currentVersion()?->version)->toBe('3')
        ->and((new CheckoutLegalTexts)->forBrand((string) $brand->getKey())[0]['version'])->toBe('3');
});
