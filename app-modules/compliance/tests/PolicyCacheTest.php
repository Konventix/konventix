<?php

declare(strict_types=1);

use Konventix\Compliance\Actions\GrantConsent;
use Konventix\Compliance\Enums\PolicyBindingKind;
use Konventix\Compliance\Models\Policy;
use Konventix\Compliance\Models\PolicyBinding;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Compliance\Support\OutstandingConsents;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Models\Brand;

/**
 * 0.24.2 B9. Helper names prefixed `policyCache*` (Pest helpers are global).
 */
beforeEach(function (): void {
    config(['cache.stores.brand-policies' => ['driver' => 'array', 'serialize' => true], 'cache.brand_store' => 'brand-policies']);
});

function policyCacheRequest(Closure $work): array
{
    return queryBudgetQueries($work);
}

function policyCacheRequired(string $slug = 'terms', bool $requiresConsent = true): PolicyVersion
{
    $policy = Policy::factory()->create(['slug' => $slug, 'name' => ucfirst($slug)]);

    return PolicyVersion::factory()->for($policy)->published()->create(['requires_consent' => $requiresConsent]);
}

it('reads the resolved policies of a brand from the cache once warm', function (): void {
    $brand = $this->withBrand();
    policyCacheRequired('terms');
    $id = (string) $brand->getKey();

    policyCacheRequest(fn () => Policy::resolvedFor($id));

    $resolved = null;
    $queries = policyCacheRequest(function () use ($id, &$resolved): void {
        $resolved = Policy::resolvedFor($id);
        Policy::resolveFor($id, 'terms');
    });

    expect($queries)->toBe([])
        ->and($resolved->pluck('slug')->all())->toBe(['terms'])
        ->and($resolved->first()->exists)->toBeTrue();
});

it('sees a new, renamed and deleted policy on the next request', function (): void {
    $brand = $this->withBrand();
    $id = (string) $brand->getKey();
    expect(Policy::resolvedFor($id))->toHaveCount(0);

    $policy = Policy::factory()->create(['slug' => 'privacy', 'name' => 'Privacy']);
    expect(Policy::resolveFor($id, 'privacy')?->name)->toBe('Privacy');

    $policy->update(['name' => 'Privacy notice']);
    app()->forgetScopedInstances();
    expect(Policy::resolveFor($id, 'privacy')?->name)->toBe('Privacy notice');

    $policy->delete();
    app()->forgetScopedInstances();
    expect(Policy::resolveFor($id, 'privacy'))->toBeNull();
});

it('bumps every brand when the operator publishes a policy for all of them', function (): void {
    $one = $this->withBrand();
    $two = Brand::factory()->create();

    app(OutstandingConsents::class)->unboundPolicyIds((string) $two->getKey());
    expect(Policy::resolvedFor((string) $two->getKey()))->toHaveCount(0);

    Policy::factory()->operatorWide()->create(['slug' => 'terms', 'name' => 'Operator terms']);

    app()->forgetScopedInstances();
    expect(Policy::resolvedFor((string) $two->getKey())->pluck('slug')->all())->toBe(['terms'])
        ->and(Policy::resolvedFor((string) $one->getKey())->pluck('slug')->all())->toBe(['terms']);
});

it('moves a policy out of the unbound set when a binding is written and back when it is removed', function (): void {
    $brand = $this->withBrand();
    $id = (string) $brand->getKey();
    $version = policyCacheRequired('terms');
    $policyId = (string) $version->policy_id;
    $outstanding = fn (): array => app(OutstandingConsents::class)->unboundPolicyIds($id);

    expect($outstanding())->toBe([$policyId]);

    $binding = PolicyBinding::factory()->create(['policy_id' => $policyId, 'kind' => PolicyBindingKind::Event, 'target_key' => 'e1']);
    app()->forgetScopedInstances();
    expect($outstanding())->toBe([]);

    $binding->delete();
    app()->forgetScopedInstances();
    expect($outstanding())->toBe([$policyId]);
});

it('reads version state live, so a version that becomes effective needs no write', function (): void {
    $brand = $this->withBrand();
    $subject = 'subject-1';
    $version = policyCacheRequired('terms');
    $version->forceFill(['effective_at' => now()->addHour()])->save();

    app()->forgetScopedInstances();
    expect(app(OutstandingConsents::class)->subjectHasOutstanding($subject))->toBeFalse();

    $this->travel(2)->hours();
    app()->forgetScopedInstances();
    $this->withBrand($brand);

    expect(app(OutstandingConsents::class)->subjectHasOutstanding($subject))->toBeTrue();
});

it('shows a newly published required version on the next request', function (): void {
    $brand = $this->withBrand();
    $policy = Policy::factory()->create(['slug' => 'terms', 'name' => 'Terms']);
    expect(app(OutstandingConsents::class)->subjectHasOutstanding('s1'))->toBeFalse();

    PolicyVersion::factory()->for($policy)->published()->create(['requires_consent' => true]);

    app()->forgetScopedInstances();
    $this->withBrand($brand);
    expect(app(OutstandingConsents::class)->subjectHasOutstanding('s1'))->toBeTrue();
});

it('asks the database for outstanding consent once per request and sees a consent given in it', function (): void {
    // The answer is memoised per brand, subject and *second*
    // (`OutstandingConsents::memoised()`): a measured block that straddles a
    // second boundary asks again and reads three times. That happened once on
    // a loaded CI runner (#561). The budget is measured on a frozen clock.
    $this->freezeSecond();
    $brand = $this->withBrand();
    $version = policyCacheRequired('terms');
    $outstanding = app(OutstandingConsents::class);
    // queryBudgetQueries() forgets the scoped instances, brand context included.
    queryBudgetQueries(function () use ($outstanding, $brand): void {
        $this->withBrand($brand);
        $outstanding->subjectHasOutstanding('s1');
    });

    $queries = queryBudgetQueries(function () use ($outstanding, $brand): void {
        $this->withBrand($brand);
        expect($outstanding->subjectHasOutstanding('s1'))->toBeTrue()
            ->and($outstanding->subjectHasOutstanding('s1'))->toBeTrue()
            ->and($outstanding->subjectHasOutstandingContract('s1'))->toBeFalse()
            ->and($outstanding->subjectHasOutstandingContract('s1'))->toBeFalse();
    });
    $versionReads = count(array_filter($queries, fn (string $sql): bool => str_contains($sql, '"policy_versions"')));
    expect($versionReads)->toBeLessThanOrEqual(2);

    $this->withBrand($brand);
    app(GrantConsent::class)('s1', $version, 'test');
    expect(app(OutstandingConsents::class)->subjectHasOutstanding('s1'))->toBeFalse();
});

it('does not answer for a request without a brand', function (): void {
    $this->withBrand();
    policyCacheRequired('terms');
    app(BrandContext::class)->forget();

    expect(app(OutstandingConsents::class)->subjectHasOutstanding('s1'))->toBeFalse();
});

it('bumps the policies scope on a real change but not on a no-op save', function (): void {
    $brand = $this->withBrand();
    $id = (string) $brand->getKey();
    $policy = Policy::factory()->create(['slug' => 'terms', 'name' => 'Terms']);
    $binding = PolicyBinding::factory()->create(['policy_id' => $policy->getKey(), 'kind' => PolicyBindingKind::Event, 'target_key' => 'e1']);
    $cache = app(BrandCache::class);
    $version = fn (): int => $cache->scopeVersion($id, 'policies');
    $before = $version();

    // Fresh instances: a just-created model keeps wasRecentlyCreated.
    Policy::resolvedFor($id)->first()->save();
    PolicyBinding::query()->findOrFail($binding->getKey())->save();
    expect($version())->toBe($before);

    $policy->update(['name' => 'Terms v2']);
    expect($version())->toBeGreaterThan($before);
});

it('asks again once the clock has moved on a second, so an effective date that passed in between counts (#561)', function (): void {
    $this->freezeSecond();
    $brand = $this->withBrand();
    policyCacheRequired('terms');
    $outstanding = app(OutstandingConsents::class);
    // Warm the brand's policy cache; queryBudgetQueries() forgets the scoped instances.
    queryBudgetQueries(function () use ($outstanding, $brand): void {
        $this->withBrand($brand);
        $outstanding->subjectHasOutstanding('s1');
    });

    $queries = queryBudgetQueries(function () use ($outstanding, $brand): void {
        $this->withBrand($brand);
        $outstanding->subjectHasOutstanding('s1');
        $outstanding->subjectHasOutstanding('s1');
        $this->travel(1)->seconds();
        $outstanding->subjectHasOutstanding('s1');
    });

    expect(count(array_filter($queries, fn (string $sql): bool => str_contains($sql, '"policy_versions"'))))->toBe(2);
});
