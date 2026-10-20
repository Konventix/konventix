<?php

declare(strict_types=1);

use Konventix\Compliance\Models\Policy;
use Konventix\Compliance\Models\PolicyBinding;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Compliance\Models\RetentionRule;
use Konventix\Compliance\Queries\EditablePoliciesQuery;
use Konventix\Compliance\Queries\PoliciesAdminQuery;
use Konventix\Compliance\Queries\PolicyBindingsQuery;
use Konventix\Compliance\Queries\PolicyVersionsQuery;
use Konventix\Compliance\Queries\RetentionRulesQuery;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * Fail closed (final review, 0.32.0): a person whose console scope is not
 * resolved reads no brand's rows. Where a Query's rule is "brand rows plus
 * the operator-wide ones", the operator-wide ones remain.
 */
function complianceUnresolvedFixture(): array
{
    $brand = test()->withBrand();
    $operatorWide = Policy::factory()->create(['brand_id' => null, 'slug' => 'wide']);
    $branded = Policy::factory()->create(['brand_id' => $brand->getKey(), 'slug' => 'own']);
    PolicyVersion::factory()->for($branded)->create();
    PolicyBinding::factory()->for($branded)->create();
    RetentionRule::factory()->create(['brand_id' => null]);
    RetentionRule::factory()->create(['brand_id' => $brand->getKey()]);

    expect(app(ConsoleScope::class)->isResolved())->toBeFalse();

    return [Actor::fromPrincipal(User::factory()->create()), $operatorWide, $branded];
}

it('lists only operator-wide policies and retention rules when the scope is unresolved', function (): void {
    [$actor, $operatorWide] = complianceUnresolvedFixture();

    expect((new PoliciesAdminQuery)->for($actor)->pluck('id')->all())->toBe([$operatorWide->getKey()])
        ->and((new RetentionRulesQuery)->for($actor)->whereNotNull('brand_id')->count())->toBe(0)
        ->and((new RetentionRulesQuery)->for($actor)->whereNull('brand_id')->count())->toBeGreaterThan(0)
        ->and((new RetentionRulesQuery)->for($actor, null, true)->count())->toBe(0);
});

it('reads no row of the policy finders when the scope is unresolved', function (string $query, string $model): void {
    [$actor] = complianceUnresolvedFixture();

    expect($model::withoutBrandScope()->count())->toBeGreaterThan(0)
        ->and((new $query)->for($actor)->count())->toBe(0);
})->with([
    'policies' => [EditablePoliciesQuery::class, Policy::class],
    'versions' => [PolicyVersionsQuery::class, PolicyVersion::class],
    'bindings' => [PolicyBindingsQuery::class, PolicyBinding::class],
]);

it('still reads every row of the policy finders as a system actor', function (): void {
    complianceUnresolvedFixture();

    expect((new EditablePoliciesQuery)->for(Actor::system('compliance:test'))->count())->toBe(2);
});

it('refuses a policy create with an invalid brand id before validating it', function (mixed $input): void {
    [, $admin] = complianceOperator(['platform.access-admin', 'compliance.view-policies']);

    $this->actingAs($admin)
        ->post('http://admin.compliance.test/admin/policies', ['brand_id' => $input, 'name' => 'x', 'slug' => 'x'])
        ->assertForbidden();
})->with(['not a ulid' => ['nope'], 'an array' => [['a']]]);
