<?php

declare(strict_types=1);

use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Models\User;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Registration\Actions\Concerns\SyncsTypeEntryConditions;
use Konventix\Registration\Data\RegistrationFormData;
use Konventix\Registration\Models\EntryCondition;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Offers\RegistrationFormCache;

/**
 * A4 (spec 0.24.2): the public registration form's static part is cached per
 * type in scope `event:{id}`; `maxQuantity` is read live. Helpers prefixed
 * `formCache*`.
 */
beforeEach(function (): void {
    config([
        'cache.stores.form-cache-test' => ['driver' => 'array', 'serialize' => true],
        'cache.brand_store' => 'form-cache-test',
    ]);
    app()->forgetScopedInstances();
});

function formCacheCount(array $queries, string $table): int
{
    return count(array_filter($queries, fn (string $sql): bool => str_contains($sql, '"'.$table.'"')));
}

/** Full-row reads of a table (the ids-only pluck of the consent slot is another consumer). */
function formCacheRows(array $queries, string $table): int
{
    return count(array_filter($queries, fn (string $sql): bool => str_contains($sql, '"'.$table.'".*')));
}

function formCacheUrl(RegistrationType $type): string
{
    return "/events/{$type->event_id}/register/{$type->id}";
}

function formCacheVersion(string $brandId, string $eventId): int|string
{
    return app(BrandCache::class)->scopeVersion($brandId, RegistrationFormCache::scopeFor($eventId));
}

it('serves the static part of the form from the cache and equals the uncached props', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $condition = EntryCondition::factory()->student()->create();
    $type = RegistrationType::factory()->create(['max_quantity_per_registration' => 4]);
    $type->entryConditions()->attach($condition->id, ['position' => 0]);

    $this->actingAs($user)->get(formCacheUrl($type))->assertOk();

    app()->forgetScopedInstances();
    $queries = queryBudgetQueries(fn () => $this->actingAs($user)->get(formCacheUrl($type))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('registration/Register')
        ->has('entryConditions', 1)));

    expect(formCacheRows($queries, 'registration_entry_conditions'))->toBe(0);

    $cached = RegistrationFormData::pageProps($type->fresh());
    $plain = RegistrationFormData::fromModel($type->fresh())->toArray();
    expect($cached)->toEqual($plain);
});

it('reads maxQuantity live from the quotas on every request', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $quota = Quota::factory()->withCapacity(10)->create();
    $type = RegistrationType::factory()->create(['max_quantity_per_registration' => 8]);
    $type->quotas()->attach($quota->getKey());

    $this->actingAs($user)->get(formCacheUrl($type))->assertInertia(fn (AssertableInertia $page) => $page->where('maxQuantity', 8));

    $quota->forceFill(['consumed' => 7])->save();
    app()->forgetScopedInstances();

    $queries = queryBudgetQueries(fn () => $this->actingAs($user)->get(formCacheUrl($type))->assertInertia(fn (AssertableInertia $page) => $page->where('maxQuantity', 3)));

    expect(formCacheRows($queries, 'registration_entry_conditions'))->toBe(0)
        ->and(formCacheCount($queries, 'quotas'))->toBe(1);
});

it('shows a renamed type on the next request', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $type = RegistrationType::factory()->create(['name' => 'Weekend']);

    $this->actingAs($user)->get(formCacheUrl($type))->assertInertia(fn (AssertableInertia $page) => $page->where('name', 'Weekend'));

    $type->update(['name' => 'Full Weekend']);
    app()->forgetScopedInstances();

    $this->actingAs($user)->get(formCacheUrl($type))->assertInertia(fn (AssertableInertia $page) => $page->where('name', 'Full Weekend'));
});

it('shows an edited entry condition text on the next request', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $condition = EntryCondition::factory()->student()->create();
    $type = RegistrationType::factory()->create();
    $type->entryConditions()->attach($condition->id, ['position' => 0]);

    $this->actingAs($user)->get(formCacheUrl($type))->assertOk();

    $condition->update(['assertion_text' => 'Reworded declaration.']);
    app()->forgetScopedInstances();

    $this->actingAs($user)->get(formCacheUrl($type))->assertInertia(fn (AssertableInertia $page) => $page->where('entryConditions.0.assertionText', 'Reworded declaration.'));
});

it('bumps the event scope when a type is created and when it moves events', function (): void {
    $brand = $this->withBrand();
    $first = RegistrationType::factory()->create();
    $eventA = (string) $first->event_id;

    $before = formCacheVersion((string) $brand->getKey(), $eventA);
    $created = RegistrationType::factory()->create(['event_id' => $eventA]);
    expect(formCacheVersion((string) $brand->getKey(), $eventA))->not->toBe($before);

    $eventB = (string) RegistrationType::factory()->create()->event_id;
    $beforeA = formCacheVersion((string) $brand->getKey(), $eventA);
    $beforeB = formCacheVersion((string) $brand->getKey(), $eventB);
    $created->update(['event_id' => $eventB]);

    expect(formCacheVersion((string) $brand->getKey(), $eventA))->not->toBe($beforeA)
        ->and(formCacheVersion((string) $brand->getKey(), $eventB))->not->toBe($beforeB);
});

it('bumps the event scope when an entry condition is created with an event', function (): void {
    $brand = $this->withBrand();
    $type = RegistrationType::factory()->create();
    $eventId = (string) $type->event_id;
    $before = formCacheVersion((string) $brand->getKey(), $eventId);

    EntryCondition::factory()->student()->create(['event_id' => $eventId]);

    expect(formCacheVersion((string) $brand->getKey(), $eventId))->not->toBe($before);
});

it('shows a changed set of entry conditions after the pivot was synced', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $condition = EntryCondition::factory()->student()->create();
    $type = RegistrationType::factory()->create();

    $this->actingAs($user)->get(formCacheUrl($type))->assertInertia(fn (AssertableInertia $page) => $page->has('entryConditions', 0));

    // The editor's write path: `sync()` fires no model event.
    (new class
    {
        use SyncsTypeEntryConditions;

        public function run(RegistrationType $type, array $ids): void
        {
            $this->syncEntryConditions($type, $ids);
        }
    })->run($type, [$condition->id]);
    app()->forgetScopedInstances();

    $this->actingAs($user)->get(formCacheUrl($type))->assertInertia(fn (AssertableInertia $page) => $page->has('entryConditions', 1));
});
