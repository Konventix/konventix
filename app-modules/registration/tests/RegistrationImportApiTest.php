<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Konventix\Admission\Models\Admission;
use Konventix\Event\Events\EventCreated;
use Konventix\Identity\Actions\Imports\ImportAccount;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\ExternalReferences\ExternalReferences;
use Konventix\Platform\Imports\ImportSummaryContributor;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Registration\Actions\Imports\ImportRegistration;
use Konventix\Registration\Actions\Imports\ImportRegistrationType;
use Konventix\Registration\Data\GrantData;
use Konventix\Registration\Enums\GrantKind;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Enums\SeatingMode;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Resources\Models\ResourceClaim;
use Laravel\Pennant\Feature;

/**
 * Helper names prefixed `regImport`: Pest helpers are process-global
 * (.ai/rules/tests.md).
 *
 * @param  array<string, mixed>  $typeState
 * @return array{0: Brand, 1: string, 2: RegistrationType, 3: User, 4: string} brand, secret, type (ref type:66), user (ref user:973), event id
 */
function regImportFixture(?int $withQuota = null, array $typeState = [], bool $withSeat = false): array
{
    [$operator, , $secret] = apiTokenFor(['platform.import-data']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    app(BrandContext::class)->set($brand);
    $eventId = (string) Str::ulid();

    event(new EventCreated(
        eventId: $eventId, brandId: $brand->id, slug: 'sx31', name: 'SX31',
        startsAt: '2026-11-20 18:00:00', endsAt: '2026-11-22 14:00:00', timezone: 'Europe/Berlin', predecessorEventId: null,
    ));

    $grants = [new GrantData(kind: GrantKind::Admission, role: 'participant', quantity: 1)];
    if ($withSeat) {
        $grants[] = new GrantData(kind: GrantKind::Seating, role: 'Normal', quantity: 1, resourceTypeIds: [(string) Str::ulid()], seatingMode: SeatingMode::Pick);
    }

    $type = RegistrationType::factory()->create([
        'event_id' => $eventId, 'name' => 'Standard', 'settlement' => RegistrationSettlement::External, 'grants' => $grants, ...$typeState,
    ]);
    $user = User::factory()->create();
    // Messaging resolves an address only from its projection, so without it no mail would even be attempted.
    event(new UserRegistered(
        userId: $user->id, brandId: $brand->id, email: $user->email, displayName: $user->name,
        username: $user->username, locale: $user->locale, registeredAt: now()->toIso8601String(),
    ));
    if ($withSeat) {
        Feature::for($brand)->activate(app(ModuleGate::class)->featureName('resources'));
    }
    $refs = app(ExternalReferences::class);
    $refs->record('eventula', ImportRegistrationType::ENTITY, 'type:66', (string) $brand->getKey(), (string) $type->getKey());
    $refs->record('eventula', 'identity.account', 'user:973', (string) $brand->getKey(), (string) $user->getKey());

    if ($withQuota !== null) {
        $quota = Quota::factory()->withCapacity($withQuota)->create(['name' => 'Sitzplaetze']);
        $type->quotas()->attach($quota->getKey());
    }

    return [$brand, $secret, $type, $user, $eventId];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function regImportItem(array $overrides = []): array
{
    return ['reference' => 'ticket:503', 'account' => 'user:973', 'registrationType' => 'type:66', 'at' => '2025-10-31T09:12:00Z', 'paymentStatus' => 'paid', ...$overrides];
}

/**
 * @param  list<array<string, mixed>>  $items
 */
function regImportPost(string $secret, array $items, string $query = ''): TestResponse
{
    return test()->postJson(apiUrl('brands/sxlan/imports/registrations?source=eventula'.$query), ['items' => $items], apiHeaders($secret));
}

it('imports a paid ticket as a confirmed, backdated registration without mail', function (): void {
    [, $secret, , $user] = regImportFixture();
    Queue::fake();

    regImportPost($secret, [regImportItem()])->assertOk()->assertJsonPath('data.0.status', 'created');

    $registration = Registration::withoutGlobalScopes()->sole();

    expect($registration->status->value)->toBe('confirmed')
        ->and($registration->payment_status->value)->toBe('paid')
        ->and($registration->registrant_user_id)->toBe($user->getKey())
        ->and($registration->quantity)->toBe(1)
        ->and($registration->submitted_at->toIso8601ZuluString())->toBe('2025-10-31T09:12:00Z')
        ->and($registration->confirmed_at->toIso8601ZuluString())->toBe('2025-10-31T09:12:00Z')
        ->and($registration->created_at->toIso8601ZuluString())->toBe('2025-10-31T09:12:00Z')
        ->and(Admission::withoutGlobalScopes()->where('registration_id', $registration->id)->count())->toBe(1)
        ->and(Admission::withoutGlobalScopes()->where('registration_id', $registration->id)->sole()->created_at->toIso8601ZuluString())->toBe('2025-10-31T09:12:00Z');
    Queue::assertNotPushed(SendQueuedMessage::class);
});

it('records the mail it would have sent as suppressed instead of sending it', function (): void {
    [, $secret] = regImportFixture();

    regImportPost($secret, [regImportItem()])->assertJsonPath('data.0.status', 'created');

    $messages = MessageRecord::withoutBrandScope()->where('template_key', 'like', 'registration.%')->get();
    expect($messages->pluck('template_key')->all())->toContain('registration.confirmed')
        ->and($messages->pluck('status_reason')->unique()->all())->toBe(['suppressed_import']);
});

it('imports a free ticket as confirmed with payment status none, and its admission', function (): void {
    [, $secret] = regImportFixture();

    regImportPost($secret, [regImportItem(['reference' => 'ticket:9', 'paymentStatus' => 'none'])])->assertJsonPath('data.0.status', 'created');

    $registration = Registration::withoutGlobalScopes()->sole();
    expect($registration->status->value)->toBe('confirmed')
        ->and($registration->payment_status->value)->toBe('none')
        ->and(Admission::withoutGlobalScopes()->count())->toBe(1);
});

it('is idempotent on the ticket reference and consumes the quota once', function (): void {
    [, $secret] = regImportFixture(withQuota: 160);
    $item = regImportItem();

    regImportPost($secret, [$item, $item])->assertJsonPath('data.0.status', 'created')->assertJsonPath('data.1.status', 'existing');
    regImportPost($secret, [$item])->assertJsonPath('data.0.status', 'existing');

    expect(Quota::withoutGlobalScopes()->sole()->consumed)->toBe(1)
        ->and(Registration::withoutGlobalScopes()->count())->toBe(1)
        ->and(Admission::withoutGlobalScopes()->count())->toBe(1);
});

it('refuses an item the quota has no room for, with a coded 422, and leaves nothing behind', function (): void {
    [, $secret] = regImportFixture(withQuota: 1);

    regImportPost($secret, [regImportItem(), regImportItem(['reference' => 'ticket:2'])])
        ->assertJsonPath('data.0.status', 'created')
        ->assertJsonPath('data.1.status', 'failed')
        ->assertJsonPath('data.1.problem.status', 422)
        ->assertJsonPath('data.1.problem.code', 'quota_exhausted');

    expect(Quota::withoutGlobalScopes()->sole()->consumed)->toBe(1)
        ->and(Registration::withoutGlobalScopes()->count())->toBe(1);

    // The refused reference was not claimed: once the operator raises the quota the same item imports.
    Quota::withoutGlobalScopes()->sole()->update(['capacity' => 5]);
    regImportPost($secret, [regImportItem(['reference' => 'ticket:2'])])->assertJsonPath('data.0.status', 'created');
    expect(Quota::withoutGlobalScopes()->sole()->consumed)->toBe(2);
});

it('refuses an unknown type or account reference for that item only', function (): void {
    [, $secret] = regImportFixture();

    regImportPost($secret, [
        regImportItem(['reference' => 'ticket:2', 'registrationType' => 'type:999']),
        regImportItem(['reference' => 'ticket:3', 'account' => 'user:404']),
        regImportItem(['reference' => 'ticket:4']),
    ])->assertOk()
        ->assertJsonPath('data.0.status', 'failed')->assertJsonPath('data.0.problem.code', 'not_found')
        ->assertJsonPath('data.1.status', 'failed')->assertJsonPath('data.1.problem.code', 'not_found')
        ->assertJsonPath('data.2.status', 'created');
});

it('does not resolve a type or account recorded under another brand', function (): void {
    [$brand, $secret, $type, $user] = regImportFixture();
    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'other']);
    $refs = app(ExternalReferences::class);
    $refs->record('eventula', ImportRegistrationType::ENTITY, 'type:77', (string) $other->getKey(), (string) $type->getKey());
    $refs->record('eventula', 'identity.account', 'user:77', (string) $other->getKey(), (string) $user->getKey());

    regImportPost($secret, [
        regImportItem(['reference' => 'ticket:2', 'registrationType' => 'type:77']),
        regImportItem(['reference' => 'ticket:3', 'account' => 'user:77']),
    ])->assertJsonPath('data.0.problem.code', 'not_found')->assertJsonPath('data.1.problem.code', 'not_found');

    expect(Registration::withoutGlobalScopes()->count())->toBe(0);
});

it('refuses a type whose settlement would put a cart line in the registrant\'s cart', function (): void {
    [, $secret] = regImportFixture(typeState: ['settlement' => RegistrationSettlement::Instant]);

    regImportPost($secret, [regImportItem()])->assertJsonPath('data.0.problem.code', 'validation_failed');
    expect(Registration::withoutGlobalScopes()->count())->toBe(0);
});

it('validates the item', function (): void {
    [, $secret] = regImportFixture();

    regImportPost($secret, [
        regImportItem(['at' => 'not a time']),
        regImportItem(['paymentStatus' => 'refunded']),
        ['reference' => 'ticket:5'],
    ])->assertJsonPath('data.0.problem.code', 'validation_failed')
        ->assertJsonPath('data.1.problem.code', 'validation_failed')
        ->assertJsonPath('data.2.problem.code', 'validation_failed');
});

it('refuses a future time and a zone-less time', function (): void {
    [, $secret] = regImportFixture();

    regImportPost($secret, [
        regImportItem(['reference' => 'ticket:2', 'at' => now()->addDay()->toIso8601ZuluString()]),
        regImportItem(['reference' => 'ticket:3', 'at' => '2025-10-31 09:12:00']),
        regImportItem(['reference' => 'ticket:4', 'at' => '2025-10-31T09:12:00+02:00']),
    ])->assertJsonPath('data.0.problem.code', 'validation_failed')
        ->assertJsonPath('data.1.problem.code', 'validation_failed')
        ->assertJsonPath('data.2.status', 'created');

    expect(Registration::withoutGlobalScopes()->count())->toBe(1)
        ->and(Carbon::hasTestNow())->toBeFalse();
});

it('leaves nothing behind on a dry run', function (): void {
    [, $secret] = regImportFixture(withQuota: 10, withSeat: true);
    Queue::fake();
    $messagesBefore = MessageRecord::withoutBrandScope()->count();

    regImportPost($secret, [regImportItem()], '&dryRun=true')
        ->assertOk()->assertHeader('Konventix-Dry-Run', 'true')->assertJsonPath('data.0.status', 'created');

    expect(Registration::withoutGlobalScopes()->count())->toBe(0)
        ->and(Admission::withoutGlobalScopes()->count())->toBe(0)
        ->and(ResourceClaim::withoutGlobalScopes()->count())->toBe(0)
        ->and(MessageRecord::withoutBrandScope()->count())->toBe($messagesBefore)
        ->and(Quota::withoutGlobalScopes()->sole()->consumed)->toBe(0);
    Queue::assertNotPushed(SendQueuedMessage::class);
    regImportPost($secret, [regImportItem()])->assertJsonPath('data.0.status', 'created');
});

it('leaves no clock or import context behind for the next request', function (): void {
    [, $secret] = regImportFixture();

    regImportPost($secret, [regImportItem()])->assertOk();

    expect(Carbon::hasTestNow())->toBeFalse();
});

it('creates an unplaced seat claim for a seating grant', function (): void {
    [, $secret] = regImportFixture(withSeat: true);

    regImportPost($secret, [regImportItem()])->assertJsonPath('data.0.status', 'created');

    $claim = ResourceClaim::withoutGlobalScopes()->sole();
    expect($claim->state->value)->toBe('unplaced')
        ->and($claim->created_at->toIso8601ZuluString())->toBe('2025-10-31T09:12:00Z');
});

it('lists this source\'s imported registrations for the brand only', function (): void {
    [$brand, $secret, $type] = regImportFixture();
    regImportPost($secret, [regImportItem(), regImportItem(['reference' => 'ticket:2', 'paymentStatus' => 'none'])])->assertOk();
    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'other']);
    app(BrandContext::class)->withBrand($other, function () use ($other, $type): void {
        $strayType = RegistrationType::factory()->create(['event_id' => $type->event_id]);
        $stray = Registration::factory()->create(['registration_type_id' => $strayType->id, 'event_id' => $type->event_id]);
        app(ExternalReferences::class)->record('eventula', ImportRegistration::ENTITY, 'ticket:1', (string) $other->getKey(), (string) $stray->getKey());
    });
    app(ExternalReferences::class)->record('other-source', ImportRegistration::ENTITY, 'ticket:8', (string) $brand->getKey(), (string) Registration::withoutGlobalScopes()->first()->getKey());

    $rows = $this->getJson(apiUrl('brands/sxlan/imports/registrations?source=eventula'), apiHeaders($secret))->assertOk()->json('data');

    expect(collect($rows)->pluck('reference')->sort()->values()->all())->toBe(['ticket:2', 'ticket:503'])
        ->and($rows[0])->toHaveKeys(['reference', 'id', 'registrationTypeId', 'registrantUserId', 'status', 'paymentStatus']);
});

it('keeps the source on the next link, since a page without it answers 422', function (): void {
    [, $secret] = regImportFixture();
    regImportPost($secret, [regImportItem(), regImportItem(['reference' => 'ticket:2', 'paymentStatus' => 'none'])])->assertOk();

    $next = $this->getJson(apiUrl('brands/sxlan/imports/registrations?source=eventula&limit=1'), apiHeaders($secret))->assertOk()->json('links.next');

    expect($next)->toContain('source=eventula');
    $this->getJson($next, apiHeaders($secret))->assertOk()->assertJsonPath('meta.count', 1)->assertJsonPath('links.next', null);
});

it('answers 422 without a source', function (): void {
    [, $secret] = regImportFixture();

    $this->postJson(apiUrl('brands/sxlan/imports/registrations'), ['items' => [regImportItem()]], apiHeaders($secret))->assertStatus(422);
});

it('needs the import-data permission', function (): void {
    [$operator, , $secret] = apiTokenFor(['registration.view-registrations']);
    Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);

    regImportPost($secret, [regImportItem()])->assertOk()->assertJsonPath('data.0.problem.code', 'forbidden');
    expect(Registration::withoutGlobalScopes()->count())->toBe(0);
});

it('pins the account entity string to Identity\'s', function (): void {
    expect(ImportRegistration::ACCOUNT_ENTITY)->toBe(ImportAccount::ENTITY);
});

it('reports the import through the registration, admission and resources summary contributors', function (): void {
    [$brand, $secret] = regImportFixture(withQuota: 160, withSeat: true);
    regImportPost($secret, [regImportItem(), regImportItem(['reference' => 'ticket:2', 'paymentStatus' => 'none'])])->assertOk();

    $summary = collect(iterator_to_array(app()->tagged('konventix.import-summary')))
        ->mapWithKeys(fn (ImportSummaryContributor $c): array => [$c->key() => $c->summarize((string) $brand->getKey(), now()->subHour())]);

    expect($summary['registrations'])->toBe([
        'byStatus' => ['confirmed' => 2],
        'byPaymentStatus' => ['none' => 1, 'paid' => 1],
        'quotas' => [['name' => 'Sitzplaetze', 'capacity' => 160, 'consumed' => 2]],
    ])->and($summary['admissions'])->toBe(['issued' => 2])
        ->and($summary['resources'])->toBe(['claims' => ['unplaced' => 2, 'placed' => 0]]);
});
