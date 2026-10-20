<?php

declare(strict_types=1);

use Konventix\Compliance\Actions\BindPolicy;
use Konventix\Compliance\Actions\CreatePolicy;
use Konventix\Compliance\Actions\DraftPolicyVersion;
use Konventix\Compliance\Actions\PublishPolicyVersion;
use Konventix\Compliance\Actions\UnbindPolicy;
use Konventix\Compliance\Actions\UpdatePolicy;
use Konventix\Compliance\Actions\UpdatePolicyVersion;
use Konventix\Compliance\Data\PolicyData;
use Konventix\Compliance\Data\PolicyVersionData;
use Konventix\Compliance\Enums\PolicyBindingKind;
use Konventix\Compliance\Models\Policy;
use Konventix\Compliance\Models\PolicyBinding;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleScope;
use Spatie\Permission\PermissionRegistrar;

/**
 * Step-5 R60/R61: every policy, version and binding Action refuses a brand
 * user on an operator-wide row (the finders hid those rows before; now the
 * Action knows it too), lets an operator user through, and
 * `UpdatePolicyVersion` authorizes (#385).
 */
function policyAuthorizationBrandUser(Brand $brand): void
{
    $user = brandConsoleUser($brand, [
        'platform.access-admin',
        'compliance.view-policies',
        'compliance.manage-policies',
        'compliance.publish-policy',
        'compliance.manage-policy-bindings',
    ]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($brand->getKey());
    test()->actingAs($user);
    app(ConsoleScope::class)->resolve($brand->operator, $user);
    app(ConsoleScope::class)->activate($brand->getKey());
}

function policyAuthorizationVersionData(string $label): PolicyVersionData
{
    return PolicyVersionData::from([
        'version' => $label,
        'content' => '# Text',
        'requiresConsent' => true,
        'lawfulBasis' => 'contract',
        'effectiveAt' => null,
    ]);
}

it('refuses a brand user every write on an operator-wide policy', function (string $action, Closure $arguments): void {
    [$operator] = complianceOperator();
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'pa-brand']);
    $policy = Policy::factory()->operatorWide()->create(['slug' => 'pa-terms']);
    policyAuthorizationBrandUser($brand);

    expect(fn () => app(ActionDispatcher::class)->dispatch($action, ...$arguments($policy)))
        ->toThrow(AuthorizationDenied::class);
})->with([
    'create operator-wide' => [CreatePolicy::class, fn (Policy $policy): array => [null, PolicyData::from(['name' => 'X', 'slug' => 'pa-x'])]],
    'update' => [UpdatePolicy::class, fn (Policy $policy): array => [$policy, PolicyData::from(['name' => 'X', 'slug' => 'pa-terms'])]],
    'draft' => [DraftPolicyVersion::class, fn (Policy $policy): array => [$policy, policyAuthorizationVersionData('2027-01')]],
    'edit draft' => [UpdatePolicyVersion::class, fn (Policy $policy): array => [PolicyVersion::factory()->for($policy)->create(['brand_id' => null]), policyAuthorizationVersionData('2027-02')]],
    'publish' => [PublishPolicyVersion::class, fn (Policy $policy): array => [PolicyVersion::factory()->for($policy)->create(['brand_id' => null])]],
    'bind' => [BindPolicy::class, fn (Policy $policy): array => [$policy, PolicyBindingKind::SettlementProvider, 'stripe', null]],
    'unbind' => [UnbindPolicy::class, fn (Policy $policy): array => [PolicyBinding::factory()->for($policy)->create(['brand_id' => null])]],
]);

it('lets a brand user write their own brand\'s policy', function (): void {
    [$operator] = complianceOperator();
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'pa-own']);
    $policy = Policy::factory()->create(['brand_id' => $brand->getKey(), 'slug' => 'pa-own-terms']);
    policyAuthorizationBrandUser($brand);

    $updated = app(ActionDispatcher::class)->dispatch(UpdatePolicy::class, $policy, PolicyData::from(['name' => 'Renamed', 'slug' => 'pa-own-terms']));

    expect($updated->name)->toBe('Renamed');
});

it('refuses editing a draft without manage-policies (#385)', function (): void {
    $this->withBrand();
    $version = PolicyVersion::factory()->create();

    complianceAssertDenied(UpdatePolicyVersion::class, $version, policyAuthorizationVersionData('2027-03'));
});

it('lets an operator user edit an operator-wide draft through the console', function (): void {
    [$operator, $admin] = complianceOperator();
    $policy = Policy::factory()->operatorWide()->create(['slug' => 'pa-op']);
    $draft = PolicyVersion::factory()->for($policy)->create(['brand_id' => null, 'version' => '2027-04']);

    $this->actingAs($admin)
        ->put("http://admin.compliance.test/admin/policy-versions/{$draft->getKey()}", [
            'version' => '2027-04',
            'content' => '# Changed',
            'requiresConsent' => true,
            'lawfulBasis' => 'contract',
        ])
        ->assertRedirect();

    expect($draft->refresh()->content)->toBe('# Changed');
});
