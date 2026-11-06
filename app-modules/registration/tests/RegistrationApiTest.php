<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Event\Events\EventCreated;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Registration\Enums\EntryConditionAssertionState;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Models\EntryCondition;
use Konventix\Registration\Models\EntryConditionAssertion;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;

/**
 * #738: registrations, entry conditions, quotas and type create through the
 * token API, over the console's own Queries and Actions. Helper names are
 * prefixed `regApi` (Pest helpers are process-global, .ai/rules/tests.md).
 */
const REG_API_ALL = [
    'registration.view-registrations', 'registration.approve-registrations', 'registration.verify-entry-conditions',
    'registration.manage-entry-conditions', 'registration.manage-quotas', 'registration.manage-registration-types',
];

/**
 * @param  list<string>  $permissions
 * @return array{secret: string, brand: Brand, other: Brand, eventId: string}
 */
function regApiWorld(array $permissions = REG_API_ALL): array
{
    [$operator, , $secret] = apiTokenFor($permissions);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    $other = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'other']);
    app(BrandContext::class)->set($brand);
    $eventId = (string) Str::ulid();

    event(new EventCreated(
        eventId: $eventId, brandId: $brand->id, slug: 'sx31', name: 'SX31',
        startsAt: '2026-11-20 18:00:00', endsAt: '2026-11-22 14:00:00', timezone: 'Europe/Berlin', predecessorEventId: null,
    ));

    return ['secret' => $secret, 'brand' => $brand, 'other' => $other, 'eventId' => $eventId];
}

/** Runs the callback with another brand in context, then restores the first. */
function regApiAs(Brand $inner, Brand $outer, Closure $callback): mixed
{
    app(BrandContext::class)->set($inner);
    $result = $callback();
    app(BrandContext::class)->set($outer);

    return $result;
}

function regApiRegistrant(Brand $brand, string $name = 'Ada Lovelace'): string
{
    $id = (string) Str::ulid();
    event(new UserRegistered(userId: $id, brandId: $brand->getKey(), email: 'ada@example.test', displayName: $name, username: 'ada', locale: 'de', registeredAt: now()->toIso8601String()));

    return $id;
}

function regApiAudit(string $action): object
{
    return DB::table('audit_log_entries')->where('action', $action)->sole();
}

it('lists registrations with the registrant and filters, and nothing of another brand', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'other' => $other] = regApiWorld();
    $type = RegistrationType::factory()->requiringApproval()->create();
    $mine = Registration::factory()->forType($type)->forRegistrant(regApiRegistrant($brand))->create();
    Registration::factory()->forType($type)->confirmed()->create();
    regApiAs($other, $brand, fn () => Registration::factory()->create());

    $this->getJson(apiUrl('brands/sxlan/registrations?status=submitted'), apiHeaders($secret))
        ->assertOk()
        ->assertJsonPath('meta.count', 1)
        ->assertJsonPath('data.0.id', $mine->id)
        ->assertJsonPath('data.0.registrantName', 'Ada Lovelace')
        ->assertJsonPath('data.0.registrantEmail', 'ada@example.test')
        ->assertJsonPath('data.0.registrationTypeName', $type->name)
        ->assertJsonMissingPath('data.0.billingEmail');
    $this->getJson(apiUrl('brands/sxlan/registrations'), apiHeaders($secret))->assertJsonPath('meta.count', 2);
    $this->getJson(apiUrl('brands/sxlan/registrations?status=nonsense'), apiHeaders($secret))->assertStatus(422);
});

it('audits the list and the detail as personal data reads, and refuses a token without view-registrations', function (): void {
    ['secret' => $secret] = regApiWorld();
    $registration = Registration::factory()->create();

    $this->getJson(apiUrl('brands/sxlan/registrations'), apiHeaders($secret))->assertOk();
    $this->getJson(apiUrl("brands/sxlan/registrations/{$registration->id}"), apiHeaders($secret))->assertOk();

    expect(DB::table('audit_log_entries')->where('action', 'extensibility.api.personal-data-read')->count())->toBe(2);

    [, , $none] = apiTokenFor(['registration.manage-quotas']);
    $this->getJson(apiUrl('brands/sxlan/registrations'), apiHeaders($none))->assertForbidden();
});

it('shows one registration with its billing fields and the declarations it rests on', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'other' => $other] = regApiWorld();
    $type = RegistrationType::factory()->create();
    $declared = EntryCondition::factory()->student()->create();
    $demanded = EntryCondition::factory()->create(['key' => 'other-proof']);
    $type->entryConditions()->attach([$declared->id => ['position' => 1], $demanded->id => ['position' => 2]]);
    $registration = Registration::factory()->forType($type)->create(['billing_email' => 'billing@example.test', 'billing_city' => 'Kassel']);
    EntryConditionAssertion::factory()->create(['registration_id' => $registration->id, 'entry_condition_id' => $declared->id]);

    $this->getJson(apiUrl("brands/sxlan/registrations/{$registration->id}"), apiHeaders($secret))
        ->assertOk()
        ->assertJsonPath('data.billingEmail', 'billing@example.test')
        ->assertJsonPath('data.billingCity', 'Kassel')
        ->assertJsonCount(2, 'data.entryConditions')
        ->assertJsonPath('data.entryConditions.0.conditionId', $declared->id)
        ->assertJsonPath('data.entryConditions.1.state', null)
        ->assertJsonPath('data.entryConditions.1.stillRequired', true);

    $foreign = regApiAs($other, $brand, fn () => Registration::factory()->create());
    $this->getJson(apiUrl("brands/sxlan/registrations/{$foreign->id}"), apiHeaders($secret))->assertNotFound();
    $this->getJson(apiUrl('brands/sxlan/registrations/not-an-id'), apiHeaders($secret))->assertNotFound();
});

it('answers the figures of an event, and 404s the event of another brand', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'other' => $other, 'eventId' => $eventId] = regApiWorld();
    $type = RegistrationType::factory()->create(['event_id' => $eventId]);
    Registration::factory()->forType($type)->confirmed()->create();

    $this->getJson(apiUrl("brands/sxlan/events/{$eventId}/registration-stats"), apiHeaders($secret))
        ->assertOk()
        ->assertJsonPath('data.brandId', $brand->id)
        ->assertJsonPath('data.counts.confirmed', 1);

    $foreignEvent = (string) Str::ulid();
    regApiAs($other, $brand, fn () => event(new EventCreated(
        eventId: $foreignEvent, brandId: $other->id, slug: 'x', name: 'X',
        startsAt: '2026-11-20 18:00:00', endsAt: '2026-11-22 14:00:00', timezone: 'Europe/Berlin', predecessorEventId: null,
    )));
    $this->getJson(apiUrl("brands/sxlan/events/{$foreignEvent}/registration-stats"), apiHeaders($secret))->assertNotFound();
});

it('approves what it legally can, skips the rest and audits the token', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'other' => $other] = regApiWorld();
    $needs = RegistrationType::factory()->requiringApproval()->create();
    $open = Registration::factory()->forType($needs)->create();
    $noApproval = Registration::factory()->create();
    $foreign = regApiAs($other, $brand, fn () => Registration::factory()->forType(RegistrationType::factory()->requiringApproval()->create())->create());

    $this->postJson(apiUrl('brands/sxlan/registrations/approve'), ['ids' => [$open->id, $noApproval->id, $foreign->id]], apiHeaders($secret))
        ->assertOk()
        ->assertJsonPath('data.approvedIds', [$open->id])
        ->assertJsonCount(2, 'data.skippedIds');

    expect($open->refresh()->status)->toBe(RegistrationStatus::Approved)
        ->and($open->approved_by_user_id)->toBeNull()
        ->and(Registration::withoutGlobalScopes()->find($foreign->id)->status)->toBe(RegistrationStatus::Submitted);

    $entry = regApiAudit('registration.approved');
    expect($entry->subject_id)->toBe($open->id)
        ->and($entry->actor_type)->toBe('api_token');
});

it('refuses to approve without approve-registrations, and a dry run is refused rather than approving', function (): void {
    ['secret' => $secret] = regApiWorld(['registration.view-registrations']);
    $registration = Registration::factory()->forType(RegistrationType::factory()->requiringApproval()->create())->create();

    $this->postJson(apiUrl('brands/sxlan/registrations/approve'), ['ids' => [$registration->id]], apiHeaders($secret))->assertForbidden();
    expect($registration->refresh()->status)->toBe(RegistrationStatus::Submitted);

    [, , $full] = apiTokenFor(REG_API_ALL);
    $this->postJson(apiUrl('brands/sxlan/registrations/approve?dryRun=true'), ['ids' => [$registration->id]], apiHeaders($full))->assertStatus(400);
    expect($registration->refresh()->status)->toBe(RegistrationStatus::Submitted);
});

it('validates the bulk selection', function (): void {
    ['secret' => $secret] = regApiWorld();

    $this->postJson(apiUrl('brands/sxlan/registrations/approve'), ['ids' => []], apiHeaders($secret))->assertStatus(422);
    $this->postJson(apiUrl('brands/sxlan/registrations/approve'), ['ids' => ['nope']], apiHeaders($secret))->assertStatus(422);
});

it('waives, verifies and refuses a declaration, audits it, and 422s a decision that is none', function (): void {
    ['secret' => $secret] = regApiWorld();
    $type = RegistrationType::factory()->create();
    $condition = EntryCondition::factory()->student()->create();
    $type->entryConditions()->attach($condition->id, ['position' => 1]);
    $registration = Registration::factory()->forType($type)->create();
    $url = apiUrl("brands/sxlan/registrations/{$registration->id}/entry-conditions/{$condition->id}/decision");

    $this->postJson($url, ['state' => 'verified'], apiHeaders($secret))->assertStatus(422);
    $this->postJson($url, ['state' => 'asserted'], apiHeaders($secret))->assertStatus(422);
    $this->postJson($url, ['state' => 'waived'], apiHeaders($secret))
        ->assertOk()
        ->assertJsonPath('data.state', 'waived')
        ->assertJsonPath('data.reasonCode', 'operator_waived')
        ->assertJsonPath('data.stillRequired', true);

    $assertion = EntryConditionAssertion::withoutGlobalScopes()->sole();
    expect($assertion->state)->toBe(EntryConditionAssertionState::Waived)
        ->and($assertion->decided_by_user_id)->toBeNull();

    $this->postJson($url, ['state' => 'refused', 'reasonCode' => 'document_invalid'], apiHeaders($secret))->assertOk()->assertJsonPath('data.state', 'refused');

    $entry = DB::table('audit_log_entries')->where('action', 'registration.entry-condition.decided')->orderBy('created_at')->first();
    expect($entry->subject_id)->toBe($registration->id)->and($entry->actor_type)->toBe('api_token');
});

it('refuses a decision without verify-entry-conditions and for a registration of another brand', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'other' => $other] = regApiWorld(['registration.view-registrations']);
    $condition = EntryCondition::factory()->student()->create();
    $registration = Registration::factory()->create();

    $this->postJson(apiUrl("brands/sxlan/registrations/{$registration->id}/entry-conditions/{$condition->id}/decision"), ['state' => 'waived'], apiHeaders($secret))->assertForbidden();

    [, , $full] = apiTokenFor(REG_API_ALL);
    $foreign = regApiAs($other, $brand, fn () => Registration::factory()->create());
    $this->postJson(apiUrl("brands/sxlan/registrations/{$foreign->id}/entry-conditions/{$condition->id}/decision"), ['state' => 'waived'], apiHeaders($full))->assertNotFound();
    expect(EntryConditionAssertion::withoutGlobalScopes()->count())->toBe(0);
});

it('creates, updates and archives an entry condition, audited and scoped to the brand', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'other' => $other] = regApiWorld();
    $body = ['key' => 'student', 'name' => 'Student', 'assertionText' => 'I am a student.', 'verification' => 'operator_checked'];

    $id = $this->postJson(apiUrl('brands/sxlan/entry-conditions'), $body, apiHeaders($secret))
        ->assertCreated()->assertJsonPath('data.key', 'student')->assertJsonPath('data.archived', false)->json('data.id');
    $this->postJson(apiUrl('brands/sxlan/entry-conditions'), $body, apiHeaders($secret))->assertStatus(422);

    $this->putJson(apiUrl("brands/sxlan/entry-conditions/{$id}"), [...$body, 'name' => 'Pupil or student'], apiHeaders($secret))
        ->assertOk()->assertJsonPath('data.name', 'Pupil or student');
    $this->getJson(apiUrl('brands/sxlan/entry-conditions'), apiHeaders($secret))->assertJsonPath('meta.count', 1);

    $this->postJson(apiUrl("brands/sxlan/entry-conditions/{$id}/archive"), [], apiHeaders($secret))->assertOk()->assertJsonPath('data.archived', true);
    $this->getJson(apiUrl('brands/sxlan/entry-conditions'), apiHeaders($secret))->assertJsonPath('meta.count', 0);
    $this->getJson(apiUrl('brands/sxlan/entry-conditions?archived=yes'), apiHeaders($secret))->assertJsonPath('meta.count', 1);

    foreach (['created', 'updated', 'archived'] as $what) {
        expect(regApiAudit("registration.entry-condition.{$what}")->actor_type)->toBe('api_token');
    }

    $foreign = regApiAs($other, $brand, fn () => EntryCondition::factory()->create());
    $this->putJson(apiUrl("brands/sxlan/entry-conditions/{$foreign->id}"), $body, apiHeaders($secret))->assertNotFound();
    $this->postJson(apiUrl("brands/sxlan/entry-conditions/{$foreign->id}/archive"), [], apiHeaders($secret))->assertNotFound();
});

it('refuses entry-condition writes and reads without manage-entry-conditions, and a dry run create leaves nothing', function (): void {
    ['secret' => $secret] = regApiWorld(['registration.view-registrations']);
    $body = ['key' => 'student', 'name' => 'Student', 'assertionText' => 'I am a student.', 'verification' => 'operator_checked'];

    $this->postJson(apiUrl('brands/sxlan/entry-conditions'), $body, apiHeaders($secret))->assertForbidden();
    $this->getJson(apiUrl('brands/sxlan/entry-conditions'), apiHeaders($secret))->assertForbidden();

    [, , $full] = apiTokenFor(REG_API_ALL);
    $this->postJson(apiUrl('brands/sxlan/entry-conditions?dryRun=true'), $body, apiHeaders($full))->assertCreated()->assertHeader('Konventix-Dry-Run', 'true');
    expect(EntryCondition::withoutGlobalScopes()->count())->toBe(0)
        ->and(DB::table('audit_log_entries')->where('action', 'registration.entry-condition.created')->count())->toBe(0);
});

it('updates a quota, audited, and refuses to go below what is taken', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'other' => $other] = regApiWorld();
    $quota = Quota::factory()->create(['capacity' => 10, 'consumed' => 6]);

    $this->putJson(apiUrl("brands/sxlan/quotas/{$quota->id}"), ['name' => 'Seats', 'capacity' => 5], apiHeaders($secret))->assertStatus(422);
    $this->putJson(apiUrl("brands/sxlan/quotas/{$quota->id}"), ['name' => 'Seats', 'capacity' => 20], apiHeaders($secret))
        ->assertOk()->assertJsonPath('data.capacity', 20)->assertJsonPath('data.consumed', 6)->assertJsonMissingPath('data.registrationTypeIds');

    $entry = regApiAudit('registration.quota-updated');
    expect($entry->subject_id)->toBe($quota->id)->and($entry->actor_type)->toBe('api_token');

    $foreign = regApiAs($other, $brand, fn () => Quota::factory()->create());
    $this->putJson(apiUrl("brands/sxlan/quotas/{$foreign->id}"), ['name' => 'X', 'capacity' => 1], apiHeaders($secret))->assertNotFound();
});

it('refuses a quota update without manage-quotas and leaves the quota alone on a dry run', function (): void {
    ['secret' => $secret] = regApiWorld(['registration.view-registrations']);
    $quota = Quota::factory()->create(['capacity' => 10]);

    $this->putJson(apiUrl("brands/sxlan/quotas/{$quota->id}"), ['name' => 'Seats', 'capacity' => 20], apiHeaders($secret))->assertForbidden();

    [, , $full] = apiTokenFor(REG_API_ALL);
    $this->putJson(apiUrl("brands/sxlan/quotas/{$quota->id}?dryRun=true"), ['name' => 'Seats', 'capacity' => 20], apiHeaders($full))->assertOk();
    expect($quota->refresh()->capacity)->toBe(10);
});

it('creates a registration type for the path event, audited, and 404s an event of another brand', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'other' => $other, 'eventId' => $eventId] = regApiWorld();
    $body = ['name' => 'Day ticket', 'settlement' => 'free', 'visibility' => 'public', 'approval' => 'none', 'confirmationGate' => 'on_submit', 'termsDays' => 14, 'grants' => []];

    $id = $this->postJson(apiUrl("brands/sxlan/events/{$eventId}/registration-types"), $body, apiHeaders($secret))
        ->assertCreated()->assertJsonPath('data.name', 'Day ticket')->json('data.id');

    expect(RegistrationType::withoutGlobalScopes()->findOrFail($id)->event_id)->toBe($eventId);
    $entry = regApiAudit('registration.type-created');
    expect($entry->subject_id)->toBe($id)->and($entry->actor_type)->toBe('api_token');

    $foreignEvent = (string) Str::ulid();
    regApiAs($other, $brand, fn () => event(new EventCreated(
        eventId: $foreignEvent, brandId: $other->id, slug: 'x', name: 'X',
        startsAt: '2026-11-20 18:00:00', endsAt: '2026-11-22 14:00:00', timezone: 'Europe/Berlin', predecessorEventId: null,
    )));
    // Even an eventId in the body does not move it: the path's event decides.
    $this->postJson(apiUrl("brands/sxlan/events/{$foreignEvent}/registration-types"), [...$body, 'eventId' => $eventId], apiHeaders($secret))->assertNotFound();
    $this->postJson(apiUrl("brands/sxlan/events/{$eventId}/registration-types"), [...$body, 'eventId' => $foreignEvent], apiHeaders($secret))->assertCreated();
    expect(RegistrationType::withoutGlobalScopes()->where('event_id', $foreignEvent)->count())->toBe(0);
});

it('refuses a type create without manage-registration-types and leaves nothing on a dry run', function (): void {
    ['secret' => $secret, 'eventId' => $eventId] = regApiWorld(['registration.view-registrations']);
    $body = ['name' => 'Day ticket', 'settlement' => 'free', 'visibility' => 'public', 'approval' => 'none', 'confirmationGate' => 'on_submit', 'termsDays' => 14, 'grants' => []];

    $this->postJson(apiUrl("brands/sxlan/events/{$eventId}/registration-types"), $body, apiHeaders($secret))->assertForbidden();

    [, , $full] = apiTokenFor(REG_API_ALL);
    $this->postJson(apiUrl("brands/sxlan/events/{$eventId}/registration-types?dryRun=true"), $body, apiHeaders($full))->assertCreated();
    expect(RegistrationType::withoutGlobalScopes()->count())->toBe(0);
});
