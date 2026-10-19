<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\ExternalReferences\ExternalReferences;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Registration\Actions\Imports\ImportRegistrationType;
use Konventix\Registration\Actions\UpdateQuota;
use Konventix\Registration\Data\QuotaData;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\RegistrationType;
use Spatie\Permission\PermissionRegistrar;

it('creates a quota for a category and links it to exactly the listed types', function (): void {
    [$operator, , $secret] = apiTokenFor(['registration.manage-quotas', 'registration.view-registrations']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    app(BrandContext::class)->set($brand);
    [$a, $b, $c] = RegistrationType::factory()->count(3)->create()->all();
    $category = (string) Str::ulid();

    $quotaId = $this->postJson(apiUrl('brands/sxlan/quotas'), ['name' => 'Sitzplätze', 'capacity' => 160, 'resourceTypeId' => $category], apiHeaders($secret))
        ->assertStatus(201)->json('data.id');
    $this->putJson(apiUrl("brands/sxlan/quotas/{$quotaId}/registration-types"), ['registrationTypes' => [$a->id, $b->id]], apiHeaders($secret))->assertOk();
    $this->putJson(apiUrl("brands/sxlan/quotas/{$quotaId}/registration-types"), ['registrationTypes' => [$b->id, $c->id]], apiHeaders($secret))->assertOk();

    $this->getJson(apiUrl('brands/sxlan/quotas'), apiHeaders($secret))
        ->assertJsonPath('data.0.consumed', 0)
        ->assertJsonPath('data.0.registrationTypeIds', collect([$b->id, $c->id])->sort()->values()->all());
    expect(Quota::withoutGlobalScopes()->sole()->resource_type_id)->toBe($category);
});

it('404s a type of another brand', function (): void {
    [$operator, , $secret] = apiTokenFor(['registration.manage-quotas']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    $other = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'other']);
    app(BrandContext::class)->set($other);
    $foreign = RegistrationType::factory()->create();
    app(BrandContext::class)->set($brand);

    $quotaId = $this->postJson(apiUrl('brands/sxlan/quotas'), ['name' => 'Q', 'capacity' => 5], apiHeaders($secret))->json('data.id');

    $this->putJson(apiUrl("brands/sxlan/quotas/{$quotaId}/registration-types"), ['registrationTypes' => [$foreign->id]], apiHeaders($secret))->assertNotFound();
});

it('requires source when a ref entry is used', function (): void {
    [$operator, , $secret] = apiTokenFor(['registration.manage-quotas']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    app(BrandContext::class)->set($brand);
    $quotaId = $this->postJson(apiUrl('brands/sxlan/quotas'), ['name' => 'Q', 'capacity' => 5], apiHeaders($secret))->json('data.id');

    $this->putJson(apiUrl("brands/sxlan/quotas/{$quotaId}/registration-types"), ['registrationTypes' => ['ref:abc']], apiHeaders($secret))
        ->assertStatus(422);
});

it('leaves consumed untouched when linking', function (): void {
    [$operator, , $secret] = apiTokenFor(['registration.manage-quotas', 'registration.view-registrations']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    app(BrandContext::class)->set($brand);
    $type = RegistrationType::factory()->create();
    $quotaId = $this->postJson(apiUrl('brands/sxlan/quotas'), ['name' => 'Q', 'capacity' => 5], apiHeaders($secret))->json('data.id');
    Quota::withoutGlobalScopes()->whereKey($quotaId)->update(['consumed' => 3]);

    $this->putJson(apiUrl("brands/sxlan/quotas/{$quotaId}/registration-types"), ['registrationTypes' => [$type->id]], apiHeaders($secret))
        ->assertOk()->assertJsonPath('data.consumed', 3);
    expect(Quota::withoutGlobalScopes()->find($quotaId)->consumed)->toBe(3);
});

function quotaApiFixture(array $permissions = ['registration.manage-quotas', 'registration.view-registrations']): array
{
    [$operator, , $secret] = apiTokenFor($permissions);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    app(BrandContext::class)->set($brand);

    return [$brand, $secret];
}

it('resolves ref entries through the source and 404s an unknown ref', function (): void {
    [$brand, $secret] = quotaApiFixture();
    $type = RegistrationType::factory()->create();
    app(ExternalReferences::class)
        ->record('eventula', ImportRegistrationType::ENTITY, 'type:68', $brand->getKey(), $type->id);
    $quotaId = $this->postJson(apiUrl('brands/sxlan/quotas'), ['name' => 'Q', 'capacity' => 5], apiHeaders($secret))->json('data.id');
    $url = apiUrl("brands/sxlan/quotas/{$quotaId}/registration-types?source=eventula");

    $this->putJson($url, ['registrationTypes' => ['ref:type:68']], apiHeaders($secret))
        ->assertOk()->assertJsonPath('data.registrationTypeIds', [$type->id]);
    $this->putJson($url, ['registrationTypes' => ['ref:nope']], apiHeaders($secret))->assertNotFound();
});

it('keeps a types other quotas when linking and unlinking', function (): void {
    [, $secret] = quotaApiFixture();
    $type = RegistrationType::factory()->create();
    $b = Quota::factory()->create();
    $type->quotas()->attach($b->id);
    $a = $this->postJson(apiUrl('brands/sxlan/quotas'), ['name' => 'A', 'capacity' => 5], apiHeaders($secret))->json('data.id');
    $url = apiUrl("brands/sxlan/quotas/{$a}/registration-types");

    $this->putJson($url, ['registrationTypes' => [$type->id]], apiHeaders($secret))->assertOk();
    expect($type->quotas()->pluck('quotas.id')->sort()->values()->all())->toBe(collect([$a, $b->id])->sort()->values()->all());

    $this->putJson($url, ['registrationTypes' => []], apiHeaders($secret))->assertOk();
    expect($type->quotas()->pluck('quotas.id')->all())->toBe([$b->id]);
});

it('still refuses lowering capacity below consumed through the dispatcher', function (): void {
    [$brand] = quotaApiFixture();
    $quota = Quota::factory()->create(['capacity' => 10, 'consumed' => 6]);

    expect(fn () => app(ActionDispatcher::class)
        ->as(Actor::system('registration:test'))
        ->dispatch(UpdateQuota::class, $quota, QuotaData::from(['name' => 'Q', 'capacity' => 5])))
        ->toThrow(ValidationException::class);
    expect($quota->refresh()->capacity)->toBe(10);
});

it('persists nothing on a dry-run link', function (): void {
    [, $secret] = quotaApiFixture();
    $type = RegistrationType::factory()->create();
    $quotaId = $this->postJson(apiUrl('brands/sxlan/quotas'), ['name' => 'Q', 'capacity' => 5], apiHeaders($secret))->json('data.id');

    $this->putJson(apiUrl("brands/sxlan/quotas/{$quotaId}/registration-types?dryRun=true"), ['registrationTypes' => [$type->id]], apiHeaders($secret))
        ->assertOk()->assertHeader('Konventix-Dry-Run', 'true');

    expect($type->quotas()->count())->toBe(0);
});

it('refuses a link without manage-quotas before looking the quota up', function (): void {
    [, $secret] = quotaApiFixture(['registration.view-registrations']);

    $this->putJson(apiUrl('brands/sxlan/quotas/'.((string) Str::ulid()).'/registration-types'), ['registrationTypes' => []], apiHeaders($secret))
        ->assertForbidden();
});

it('answers a link with the type ids its Action returned', function (): void {
    [, $secret] = quotaApiFixture();
    [$a, $b] = RegistrationType::factory()->count(2)->create()->all();
    $quotaId = $this->postJson(apiUrl('brands/sxlan/quotas'), ['name' => 'Q', 'capacity' => 5], apiHeaders($secret))->json('data.id');

    $this->putJson(apiUrl("brands/sxlan/quotas/{$quotaId}/registration-types"), ['registrationTypes' => [$b->id, $a->id]], apiHeaders($secret))
        ->assertOk()
        ->assertJsonPath('data.registrationTypeIds', collect([$a->id, $b->id])->sort()->values()->all());
});

it('applies the row rule to a token actor: refused without a resolved console scope, allowed inside it', function (): void {
    [$operator, $token] = apiTokenFor(['registration.manage-quotas']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    app(BrandContext::class)->set($brand);
    $quota = Quota::factory()->create(['name' => 'Before', 'capacity' => 10, 'consumed' => 0]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($operator->getKey());
    $dispatcher = app(ActionDispatcher::class)->as(Actor::fromPrincipal($token));
    $rename = fn () => $dispatcher->dispatch(UpdateQuota::class, $quota, QuotaData::from(['name' => 'After', 'capacity' => 10]));

    expect($rename)->toThrow(AuthorizationDenied::class);
    expect($quota->refresh()->name)->toBe('Before');

    app(ConsoleScope::class)->resolve($operator, $token);
    $rename();

    expect($quota->refresh()->name)->toBe('After');
});
