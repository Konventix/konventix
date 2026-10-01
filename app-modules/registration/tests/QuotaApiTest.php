<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\RegistrationType;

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
