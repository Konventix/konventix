<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Konventix\Event\Events\EventCreated;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Registration\Data\RegistrationTypeData;
use Konventix\Registration\Models\InvitationToken;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;

/**
 * Helper names prefixed `typeApi`: Pest helpers are process-global
 * (.ai/rules/tests.md). The event exists as Registration's read model, the
 * way a real one arrives: through `EventCreated`.
 *
 * @param  list<string>  $permissions
 * @return array{0: string, 1: string} token secret, event id
 */
function typeApiFixture(array $permissions = ['platform.import-data', 'registration.manage-registration-types', 'registration.view-registrations']): array
{
    [$operator, , $secret] = apiTokenFor($permissions);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    app(BrandContext::class)->set($brand);
    $eventId = (string) Str::ulid();

    event(new EventCreated(
        eventId: $eventId, brandId: $brand->id, slug: 'sx31', name: 'SX31',
        startsAt: '2026-11-20 18:00:00', endsAt: '2026-11-22 14:00:00', timezone: 'Europe/Berlin', predecessorEventId: null,
    ));

    return [$secret, $eventId];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function typeApiItem(array $overrides = []): array
{
    return ['reference' => 'type:68', 'name' => '+1 Tisch', 'settlement' => 'external', 'visibility' => 'link', 'approval' => 'none',
        'confirmationGate' => 'on_submit', 'unitAmountNet' => '15.00', 'taxClass' => 'standard', 'salesStart' => null, 'salesEnd' => null,
        'maxQuantityPerRegistration' => 2, 'grants' => [], ...$overrides];
}

function typeApiImport(string $secret, array $items, string $query = ''): TestResponse
{
    return test()->postJson(
        apiUrl('brands/sxlan/imports/events/slug:sx31/registration-types?source=eventula'.$query),
        ['items' => $items],
        apiHeaders($secret),
    );
}

it('imports a type with an empty grant list and answers existing on a repeat', function (): void {
    [$secret, $eventId] = typeApiFixture();

    typeApiImport($secret, [typeApiItem()])->assertJsonPath('data.0.status', 'created');
    typeApiImport($secret, [typeApiItem()])->assertJsonPath('data.0.status', 'existing');

    $type = RegistrationType::withoutGlobalScopes()->where('name', '+1 Tisch')->sole();
    expect($type->grants)->toHaveCount(0)
        ->and($type->event_id)->toBe($eventId)
        ->and($type->terms_days)->toBe(14)
        ->and($type->price_declaration->unitAmountNet)->toBe('15.00')
        ->and($type->price_declaration->display->value)->toBe('gross');
});

it('answers the type by ULID event key too', function (): void {
    [$secret, $eventId] = typeApiFixture();

    $this->postJson(apiUrl("brands/sxlan/imports/events/{$eventId}/registration-types?source=eventula"), ['items' => [typeApiItem()]], apiHeaders($secret))
        ->assertJsonPath('data.0.status', 'created');
});

it('leaves nothing behind on a dry run', function (): void {
    [$secret] = typeApiFixture();

    typeApiImport($secret, [typeApiItem()], '&dryRun=true')
        ->assertOk()->assertHeader('Konventix-Dry-Run', 'true')->assertJsonPath('data.0.status', 'created');

    expect(RegistrationType::withoutGlobalScopes()->count())->toBe(0);
    typeApiImport($secret, [typeApiItem()])->assertJsonPath('data.0.status', 'created');
});

it('refuses a same-name type that has no reference', function (): void {
    [$secret, $eventId] = typeApiFixture();
    RegistrationType::factory()->create(['event_id' => $eventId, 'name' => '+1 Tisch']);

    typeApiImport($secret, [typeApiItem()])
        ->assertJsonPath('data.0.status', 'failed')->assertJsonPath('data.0.problem.status', 422);
    expect(RegistrationType::withoutGlobalScopes()->count())->toBe(1);
});

it('404s an unknown event', function (): void {
    [$secret] = typeApiFixture();

    $this->postJson(apiUrl('brands/sxlan/imports/events/slug:nope/registration-types?source=eventula'), ['items' => [typeApiItem()]], apiHeaders($secret))
        ->assertNotFound();
});

it('replaces the whole grant list in one write', function (): void {
    [$secret] = typeApiFixture();
    typeApiImport($secret, [typeApiItem(['name' => 'Standard', 'reference' => 'type:66'])]);
    $type = RegistrationType::withoutGlobalScopes()->where('name', 'Standard')->sole();
    $category = (string) Str::ulid();

    $body = [...RegistrationTypeData::fromModel($type)->toArray(), 'grants' => [
        ['kind' => 'admission', 'role' => 'participant', 'quantity' => 1, 'resourceTypeId' => null, 'resourceTypeIds' => null, 'seatingMode' => null],
        ['kind' => 'seating', 'role' => 'Normal', 'quantity' => 1, 'resourceTypeId' => null, 'resourceTypeIds' => [$category], 'seatingMode' => 'pick'],
        ['kind' => 'resource_claim', 'role' => 'mug', 'quantity' => 1, 'resourceTypeId' => null, 'resourceTypeIds' => null, 'seatingMode' => null],
    ]];

    $this->putJson(apiUrl('brands/sxlan/registration-types/'.$type->id), $body, apiHeaders($secret))->assertOk();

    expect($type->fresh()->grants)->toHaveCount(3);
});

it('refuses a grant list with two seating entries', function (): void {
    [$secret] = typeApiFixture();
    typeApiImport($secret, [typeApiItem()]);
    $type = RegistrationType::withoutGlobalScopes()->sole();
    $seating = fn (): array => ['kind' => 'seating', 'role' => 'Normal', 'quantity' => 1, 'resourceTypeId' => null, 'resourceTypeIds' => [(string) Str::ulid()], 'seatingMode' => 'pick'];

    $this->putJson(
        apiUrl('brands/sxlan/registration-types/'.$type->id),
        [...RegistrationTypeData::fromModel($type)->toArray(), 'grants' => [$seating(), $seating()]],
        apiHeaders($secret),
    )->assertStatus(422)->assertJsonPath('code', 'validation_failed');

    expect($type->fresh()->grants)->toHaveCount(0);
});

it('lists the types of an event with grants, resourceTypeIds and the reference', function (): void {
    [$secret] = typeApiFixture();
    $category = (string) Str::ulid();
    typeApiImport($secret, [typeApiItem(['grants' => [
        ['kind' => 'seating', 'role' => 'Normal', 'quantity' => 1, 'resourceTypeId' => null, 'resourceTypeIds' => [$category], 'seatingMode' => 'pick'],
    ]])])->assertJsonPath('data.0.status', 'created');

    $this->getJson(apiUrl('brands/sxlan/events/slug:sx31/registration-types'), apiHeaders($secret))
        ->assertOk()
        ->assertJsonPath('data.0.reference', 'type:68')
        ->assertJsonPath('data.0.name', '+1 Tisch')
        ->assertJsonPath('data.0.unitAmountNet', '15.00')
        ->assertJsonPath('data.0.taxClass', 'standard')
        ->assertJsonPath('data.0.settlement', 'external')
        ->assertJsonPath('data.0.visibility', 'link')
        ->assertJsonPath('data.0.grants.0.kind', 'seating')
        ->assertJsonPath('data.0.grants.0.resourceTypeIds.0', $category)
        ->assertJsonPath('data.0.quotaIds', []);
});

it('deletes an unused type', function (): void {
    [$secret, $eventId] = typeApiFixture();
    $type = RegistrationType::factory()->create(['event_id' => $eventId]);

    $this->deleteJson(apiUrl('brands/sxlan/registration-types/'.$type->id), [], apiHeaders($secret))->assertNoContent();

    expect(RegistrationType::withoutGlobalScopes()->whereKey($type->id)->exists())->toBeFalse();
});

it('refuses to delete a type in use', function (string $link): void {
    [$secret, $eventId] = typeApiFixture();
    $type = RegistrationType::factory()->create(['event_id' => $eventId]);

    match ($link) {
        'registration' => Registration::factory()->create(['registration_type_id' => $type->id, 'event_id' => $eventId]),
        'quota' => $type->quotas()->attach(Quota::factory()->create()->id),
        'invitation' => InvitationToken::factory()->create(['registration_type_id' => $type->id]),
    };

    $this->deleteJson(apiUrl('brands/sxlan/registration-types/'.$type->id), [], apiHeaders($secret))
        ->assertStatus(409)->assertJsonPath('code', 'in_use');

    expect(RegistrationType::withoutGlobalScopes()->whereKey($type->id)->exists())->toBeTrue();
})->with(['registration', 'quota', 'invitation']);

it('refuses type writes without the capability', function (): void {
    [$secret, $eventId] = typeApiFixture(['registration.view-registrations']);
    $type = RegistrationType::factory()->create(['event_id' => $eventId]);

    $this->deleteJson(apiUrl('brands/sxlan/registration-types/'.$type->id), [], apiHeaders($secret))->assertForbidden();
});

it('imports types with a token that holds only import-data, the import route\'s capability', function (): void {
    [$secret] = typeApiFixture(['platform.import-data']);

    typeApiImport($secret, [typeApiItem()])->assertJsonPath('data.0.status', 'created');
});

it('refuses a type import to a token without import-data for the whole request (§5 #12)', function (): void {
    [$secret] = typeApiFixture(['registration.view-registrations']);

    typeApiImport($secret, [typeApiItem()])->assertForbidden();
});

it('refuses the type list to a token without view-registrations', function (): void {
    [$secret] = typeApiFixture(['platform.import-data', 'registration.manage-registration-types']);

    $this->getJson(apiUrl('brands/sxlan/events/slug:sx31/registration-types'), apiHeaders($secret))->assertForbidden();
});

it('refuses a type write without the capability before looking the type up', function (): void {
    [$secret] = typeApiFixture(['registration.view-registrations']);

    $this->deleteJson(apiUrl('brands/sxlan/registration-types/'.((string) Str::ulid())), [], apiHeaders($secret))->assertForbidden();
});

it('answers an updated type with the quota ids its Action returned', function (): void {
    [$secret, $eventId] = typeApiFixture();
    $type = RegistrationType::factory()->create(['event_id' => $eventId]);
    $quota = Quota::factory()->create();

    $this->putJson(
        apiUrl('brands/sxlan/registration-types/'.$type->id),
        [...RegistrationTypeData::fromModel($type)->toArray(), 'quotaIds' => [$quota->id]],
        apiHeaders($secret),
    )
        ->assertOk()
        ->assertJsonPath('data.quotaIds', [$quota->id]);
});
