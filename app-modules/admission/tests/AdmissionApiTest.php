<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Konventix\Admission\Enums\CheckInResult;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\CheckpointLane;
use Konventix\Admission\Models\EntranceEventProfile;
use Konventix\Admission\Models\EventSummary;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Mcp\McpToolRegistry;
use Konventix\Platform\Models\Brand;

/**
 * Admission's planning half on the token API (#684): the console's stats,
 * attendee list, ticket, check-in log, checkpoints, lanes and door checks over
 * the same Queries and Actions. Helper names are prefixed `admissionApi`.
 */
beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-16 18:00:00', 'UTC'));
});

/**
 * A token holding `$permissions` (every Admission capability by default), the
 * brand `sxlan` and an event of it Admission has a summary and a profile of.
 *
 * @param  list<string>|null  $permissions
 * @return array{secret: string, brand: Brand, eventId: string, headers: array<string, string>}
 */
function admissionApiWorld(?array $permissions = null): array
{
    $permissions ??= array_map(static fn (Permission $case): string => $case->value, Permission::cases());
    [$operator, , $secret] = apiTokenFor($permissions);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    app(BrandContext::class)->set($brand);
    ['eventId' => $eventId] = attendeeFixture($brand);

    return ['secret' => $secret, 'brand' => $brand, 'eventId' => $eventId, 'headers' => apiHeaders($secret)];
}

function admissionApiPath(string $eventId, string $tail, string $brand = 'sxlan'): string
{
    return apiUrl("brands/{$brand}/events/{$eventId}/{$tail}");
}

/** @return list<string> */
function admissionApiAudited(): array
{
    return DB::table('audit_log_entries')->where('action', 'like', 'admission.%')->orderBy('occurred_at')->orderBy('id')->pluck('action')->all();
}

it('adds, changes and deletes a checkpoint and its lanes, each leaving an audit entry naming the token', function (): void {
    ['eventId' => $eventId, 'headers' => $headers] = admissionApiWorld();

    $door = $this->postJson(admissionApiPath($eventId, 'checkpoints'), ['name' => 'Haupteingang', 'handsOverPickups' => true], $headers)
        ->assertCreated()
        ->assertJsonPath('data.name', 'Haupteingang')
        ->assertJsonPath('data.handsOverPickups', true)
        ->assertJsonPath('data.deletable', true)
        ->json('data.id');

    $this->postJson(admissionApiPath($eventId, 'checkpoints'), ['name' => 'haupteingang'], $headers)
        ->assertStatus(422)->assertJsonValidationErrors('name');

    $this->putJson(admissionApiPath($eventId, "checkpoints/{$door}"), ['name' => 'Nordtor'], $headers)
        ->assertOk()
        ->assertJsonPath('data.name', 'Nordtor')
        // The form is replaced as sent: a pickup switch left out keeps what the door has.
        ->assertJsonPath('data.handsOverPickups', true);

    $lane = $this->postJson(admissionApiPath($eventId, "checkpoints/{$door}/lanes"), ['name' => 'Spur 1'], $headers)
        ->assertCreated()
        ->assertJsonPath('data.lanes.0.name', 'Spur 1')
        ->json('data.lanes.0.id');
    $this->postJson(admissionApiPath($eventId, "checkpoints/{$door}/lanes"), ['name' => 'spur 1'], $headers)
        ->assertStatus(422)->assertJsonValidationErrors('name');
    $this->putJson(admissionApiPath($eventId, "checkpoints/{$door}/lanes/{$lane}"), ['name' => 'Nord'], $headers)
        ->assertOk()->assertJsonPath('data.lanes.0.name', 'Nord');

    $this->getJson(admissionApiPath($eventId, 'checkpoints'), $headers)
        ->assertOk()
        ->assertJsonPath('data.checkpoints.0.id', $door)
        ->assertJsonPath('data.checkpoints.0.lanes.0.name', 'Nord');

    $this->deleteJson(admissionApiPath($eventId, "checkpoints/{$door}/lanes/{$lane}"), [], $headers)->assertNoContent();
    $this->deleteJson(admissionApiPath($eventId, "checkpoints/{$door}"), [], $headers)->assertNoContent();

    expect(Checkpoint::withoutBrandScope()->doors()->count())->toBe(0)
        ->and(CheckpointLane::withoutBrandScope()->count())->toBe(0)
        ->and(admissionApiAudited())->toBe([
            'admission.checkpoint-saved', 'admission.checkpoint-saved', 'admission.lane-saved', 'admission.lane-saved',
            'admission.lane-deleted', 'admission.checkpoint-deleted',
        ])
        ->and(DB::table('audit_log_entries')->where('action', 'like', 'admission.%')->pluck('actor_type')->unique()->all())->toBe(['api_token']);
});

it('refuses to delete a door that still has a device, as a validation error', function (): void {
    ['eventId' => $eventId, 'headers' => $headers] = admissionApiWorld();
    $lane = entranceTestLane($eventId);

    $this->deleteJson(admissionApiPath($eventId, "checkpoints/{$lane['checkpoint']->id}"), [], $headers)
        ->assertStatus(422)->assertJsonValidationErrors('checkpoint');

    expect(Checkpoint::withoutBrandScope()->whereKey($lane['checkpoint']->id)->exists())->toBeTrue()
        ->and(admissionApiAudited())->toBe([]);
});

it('writes nothing on a dry run, and no audit entry', function (): void {
    ['eventId' => $eventId, 'headers' => $headers] = admissionApiWorld();

    $this->postJson(admissionApiPath($eventId, 'checkpoints').'?dryRun=true', ['name' => 'Probe'], $headers)->assertCreated();
    $this->putJson(admissionApiPath($eventId, 'door-checks').'?dryRun=true', ['checks' => [['label' => 'Wristband', 'scope' => 'first_entry']]], $headers)->assertOk();

    expect(Checkpoint::withoutBrandScope()->doors()->count())->toBe(0)
        ->and(EntranceEventProfile::withoutBrandScope()->where('event_id', $eventId)->sole()->eventDoorChecks())->toBe([])
        ->and(admissionApiAudited())->toBe([]);
});

it('saves the door checks as a whole list and keeps the keys of the ones kept', function (): void {
    ['eventId' => $eventId, 'headers' => $headers] = admissionApiWorld();

    $first = $this->putJson(admissionApiPath($eventId, 'door-checks'), ['checks' => [
        ['label' => 'Wristband', 'scope' => 'first_entry'],
        ['label' => 'ID', 'scope' => 'every_entry'],
    ]], $headers)->assertOk()->assertJsonPath('data.checks.1.label', 'ID')->assertJsonPath('data.maxChecks', 10);
    $key = $first->json('data.checks.0.key');

    $this->putJson(admissionApiPath($eventId, 'door-checks'), ['checks' => [['key' => $key, 'label' => 'Armband', 'scope' => 'first_entry']]], $headers)
        ->assertOk()->assertJsonCount(1, 'data.checks')->assertJsonPath('data.checks.0.key', $key);
    // A key the stored list does not hold is refused and nothing changes.
    $this->putJson(admissionApiPath($eventId, 'door-checks'), ['checks' => [['key' => (string) Str::ulid(), 'label' => 'X', 'scope' => 'first_entry']]], $headers)
        ->assertStatus(422)->assertJsonValidationErrors('checks.0.key');

    $this->getJson(admissionApiPath($eventId, 'door-checks'), $headers)
        ->assertOk()->assertJsonCount(1, 'data.checks')->assertJsonPath('data.checks.0.label', 'Armband');
    expect(admissionApiAudited())->toBe(['admission.door-checks-saved', 'admission.door-checks-saved']);
});

it('refuses every planning endpoint without manage-checkpoints, and changes nothing', function (): void {
    ['eventId' => $eventId, 'headers' => $headers] = admissionApiWorld(['admission.view-admissions', 'admission.check-in-attendees', 'admission.view-check-in-log']);
    $lane = entranceTestLane($eventId);
    $door = $lane['checkpoint']->id;

    $this->getJson(admissionApiPath($eventId, 'checkpoints'), $headers)->assertForbidden();
    $this->getJson(admissionApiPath($eventId, 'door-checks'), $headers)->assertForbidden();
    $this->postJson(admissionApiPath($eventId, 'checkpoints'), ['name' => 'Nope'], $headers)->assertForbidden();
    $this->putJson(admissionApiPath($eventId, "checkpoints/{$door}"), ['name' => 'Nope'], $headers)->assertForbidden();
    $this->postJson(admissionApiPath($eventId, "checkpoints/{$door}/lanes"), ['name' => 'Nope'], $headers)->assertForbidden();
    $this->putJson(admissionApiPath($eventId, 'door-checks'), ['checks' => []], $headers)->assertForbidden();
    $this->deleteJson(admissionApiPath($eventId, "checkpoints/{$door}"), [], $headers)->assertForbidden();

    expect(Checkpoint::withoutBrandScope()->doors()->count())->toBe(1)
        ->and(CheckpointLane::withoutBrandScope()->count())->toBe(0)
        ->and(admissionApiAudited())->toBe([]);
});

it('refuses the reads without their own capability', function (): void {
    ['eventId' => $eventId, 'headers' => $headers] = admissionApiWorld(['admission.manage-checkpoints']);
    $admission = Admission::factory()->create(['event_id' => $eventId]);

    $this->getJson(admissionApiPath($eventId, 'admission-stats'), $headers)->assertForbidden();
    $this->getJson(admissionApiPath($eventId, 'attendees'), $headers)->assertForbidden();
    $this->getJson(admissionApiPath($eventId, "tickets/{$admission->id}"), $headers)->assertForbidden();
    $this->getJson(admissionApiPath($eventId, 'check-in-log'), $headers)->assertForbidden();
    // The checkpoint reader holds none of these, so nothing was recorded as a personal-data read.
    expect(DB::table('audit_log_entries')->where('action', 'extensibility.api.personal-data-read')->count())->toBe(0);
});

it('does not find the event of another brand, nor a door, lane or ticket of another event', function (): void {
    ['eventId' => $eventId, 'headers' => $headers] = admissionApiWorld();
    $otherOperatorBrand = ticketOperatorBrand();
    ['eventId' => $foreignEvent] = attendeeFixture($otherOperatorBrand);
    app(BrandContext::class)->set(Brand::query()->where('slug', 'sxlan')->firstOrFail());

    // Another operator's event, addressed through our own brand.
    $this->getJson(admissionApiPath($foreignEvent, 'checkpoints'), $headers)->assertNotFound();
    $this->getJson(admissionApiPath($foreignEvent, 'attendees'), $headers)->assertNotFound();
    $this->postJson(admissionApiPath($foreignEvent, 'checkpoints'), ['name' => 'Nope'], $headers)->assertNotFound();
    $this->putJson(admissionApiPath($foreignEvent, 'door-checks'), ['checks' => []], $headers)->assertNotFound();
    // The same event under a brand the token has no access to.
    $this->getJson(admissionApiPath($eventId, 'checkpoints', 'nobody'), $headers)->assertNotFound();

    // A door of another event reads 404 through our own event.
    $foreignDoor = Checkpoint::factory()->forEvent((string) Str::ulid())->create();
    $door = Checkpoint::factory()->forEvent($eventId)->create();
    $this->putJson(admissionApiPath($eventId, "checkpoints/{$foreignDoor->id}"), ['name' => 'Nope'], $headers)->assertNotFound();
    $this->postJson(admissionApiPath($eventId, "checkpoints/{$foreignDoor->id}/lanes"), ['name' => 'Nope'], $headers)->assertNotFound();
    $this->deleteJson(admissionApiPath($eventId, "checkpoints/{$door->id}/lanes/".Str::ulid()), [], $headers)->assertNotFound();

    // A ticket of another event.
    $ticket = Admission::factory()->create(['event_id' => (string) Str::ulid()]);
    $this->getJson(admissionApiPath($eventId, "tickets/{$ticket->id}"), $headers)->assertNotFound();

    expect(Checkpoint::withoutBrandScope()->count())->toBe(2)->and(admissionApiAudited())->toBe([]);
});

it('lists the attendees with the holder and records a personal-data read', function (): void {
    ['brand' => $brand, 'eventId' => $eventId, 'headers' => $headers] = admissionApiWorld();
    $erika = ticketPerson(['display_name' => 'Erika Musterfrau', 'email' => 'erika@example.test']);
    $max = ticketPerson(['display_name' => 'Max Muster']);
    attendeeTicket($brand, $eventId, $erika, null, 'Visitor');
    attendeeTicket($brand, $eventId, $max, null, 'Visitor');
    attendeeTicket($brand, (string) Str::ulid(), ticketPerson(['display_name' => 'Elsewhere']));

    $page = $this->getJson(admissionApiPath($eventId, 'attendees').'?limit=1&sort=name', $headers)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.holderName', 'Erika Musterfrau')
        ->assertJsonPath('data.0.email', 'erika@example.test')
        ->assertJsonPath('data.0.ticketType', 'Visitor');
    $next = $page->json('links.next');
    expect($next)->not->toBeNull();

    $this->getJson($next, $headers)->assertOk()->assertJsonPath('data.0.holderName', 'Max Muster')->assertJsonPath('links.next', null);
    $this->getJson(admissionApiPath($eventId, 'attendees').'?search=erika', $headers)->assertOk()->assertJsonCount(1, 'data');
    $this->getJson(admissionApiPath($eventId, 'attendees').'?sort=nonsense', $headers)->assertStatus(422)->assertJsonValidationErrors('sort');

    $entries = DB::table('audit_log_entries')->where('action', 'extensibility.api.personal-data-read')->get();
    expect($entries)->toHaveCount(3)
        ->and($entries->first()->actor_type)->toBe('api_token')
        ->and(json_encode($entries->map(fn ($e) => [$e->context ?? null, $e->subject_id ?? null])))->not->toContain('erika@example.test');
});

it('shows one ticket with its history and records the read, without any badge link', function (): void {
    ['brand' => $brand, 'eventId' => $eventId, 'headers' => $headers] = admissionApiWorld();
    $holder = ticketPerson(['display_name' => 'Erika Musterfrau']);
    $ticket = attendeeTicket($brand, $eventId, $holder, null, 'Visitor');
    $lane = entranceTestLane($eventId);
    cancelTestCheckIn($lane, $ticket, '2026-10-16T10:00:00+00:00');

    $this->getJson(admissionApiPath($eventId, "tickets/{$ticket->id}"), $headers)
        ->assertOk()
        ->assertJsonPath('data.admissionId', $ticket->id)
        ->assertJsonPath('data.holderName', 'Erika Musterfrau')
        ->assertJsonCount(1, 'data.history')
        ->assertJsonPath('data.badgeUrl', null)
        ->assertJsonPath('data.labelStations', []);

    expect(DB::table('audit_log_entries')->where('action', 'extensibility.api.personal-data-read')->count())->toBe(1);
});

it('pages the check-in log newest first and filters it', function (): void {
    ['brand' => $brand, 'eventId' => $eventId, 'headers' => $headers] = admissionApiWorld();
    $ticket = attendeeTicket($brand, $eventId, ticketPerson(['display_name' => 'Erika Musterfrau']));
    $lane = entranceTestLane($eventId);
    cancelTestCheckIn($lane, $ticket, '2026-10-16T10:00:00+00:00');
    cancelTestCheckIn($lane, $ticket, '2026-10-16T10:05:00+00:00', 'in', ['result' => CheckInResult::Rejected, 'reason_code' => 'reentry_not_permitted']);
    cancelTestCheckIn($lane, $ticket, '2026-10-16T10:10:00+00:00');

    $first = $this->getJson(admissionApiPath($eventId, 'check-in-log').'?limit=2', $headers)
        ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.scannedAt', '2026-10-16T10:10:00+00:00')->assertJsonPath('data.0.holderName', 'Erika Musterfrau');
    $this->getJson($first->json('links.next'), $headers)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('links.next', null);
    $this->getJson(admissionApiPath($eventId, 'check-in-log').'?result=rejected', $headers)->assertOk()->assertJsonCount(1, 'data');
    $this->getJson(admissionApiPath($eventId, 'check-in-log').'?checkpoint='.Str::ulid(), $headers)->assertStatus(422)->assertJsonValidationErrors('checkpoint');
    $this->getJson(admissionApiPath($eventId, 'check-in-log').'?from=2026-10-16T10:07:00Z', $headers)->assertOk()->assertJsonCount(1, 'data');
});

it('counts the tickets by state', function (): void {
    ['brand' => $brand, 'eventId' => $eventId, 'headers' => $headers] = admissionApiWorld();
    attendeeTicket($brand, $eventId, ticketPerson());
    attendeeTicket($brand, $eventId, null);

    $this->getJson(admissionApiPath($eventId, 'admission-stats'), $headers)
        ->assertOk()->assertJsonPath('data.total', 2)->assertJsonPath('data.counts.issued', 2);
});

it('plans a concluded event exactly as the console does: only self-service holder changes are locked', function (): void {
    ['brand' => $brand, 'eventId' => $eventId, 'headers' => $headers] = admissionApiWorld();
    EventSummary::withoutBrandScope()->where('brand_id', $brand->id)->where('event_id', $eventId)->update(['closed_at' => now()]);

    $this->postJson(admissionApiPath($eventId, 'checkpoints'), ['name' => 'Nachlass'], $headers)->assertCreated();
    $this->getJson(admissionApiPath($eventId, 'checkpoints'), $headers)->assertOk()->assertJsonCount(1, 'data.checkpoints');
});

it('offers exactly the planning tools, the three people reads as personal data, and no way to scan or pair', function (): void {
    $specs = collect(app(McpToolRegistry::class)->all())->where('module', 'admission')->keyBy('name');

    expect($specs)->toHaveCount(13)
        ->and($specs->where('personalData', true)->keys()->sort()->values()->all())->toBe(['get_ticket', 'list_attendees', 'list_check_ins'])
        ->and($specs['delete_checkpoint']->destructive)->toBeTrue()
        ->and($specs['set_door_checks']->destructive)->toBeTrue();

    $routes = collect(Route::getRoutes()->getRoutes())->map(fn ($route) => (string) $route->getName())->filter(fn (string $name) => str_starts_with($name, 'api.v1.events.') && $specs->pluck('route')->contains($name));
    expect($routes)->toHaveCount(13)
        ->and($routes->filter(fn (string $name) => preg_match('/device|scan|pair|claim|label|badge|check-in\./', $name) === 1))->toBeEmpty();
});
