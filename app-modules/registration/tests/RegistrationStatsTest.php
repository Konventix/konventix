<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Models\BrandMailSettings;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Enums\RegistrationVisibility;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Spatie\Permission\PermissionRegistrar;

/**
 * ADR-0029: `RegistrationStatsController` is the operator console's read
 * model for the `registration/EventStatsCard` slot contribution. The admin
 * host resolves no brand, so `BrandScope` hardens brand-owned queries to
 * nothing unless the controller explicitly opts back in — see the
 * controller's docblock for why every query here uses withoutBrandScope().
 */
function registrationStatsOperator(array $permissions = ['platform.access-admin', 'registration.view-registrations']): array
{
    $operator = instanceOperator();
    $operator->forceFill(['admin_host' => 'admin.regstats.test'])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create([
        'name' => 'Operator Admin',
        'guard_name' => 'web',
        'brand_id' => $operator->getKey(),
    ]);
    $role->givePermissionTo($permissions);

    $admin = User::factory()->create();
    $admin->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    return [$operator, $admin];
}

it('404s on a brand host', function (): void {
    registrationStatsOperator();

    $this->get('http://localhost/admin/events/'.((string) Str::ulid()).'/registration-stats')
        ->assertNotFound();
});

it('403s an authenticated admin without the view-registrations capability', function (): void {
    [, $admin] = registrationStatsOperator(['platform.access-admin']);

    $this->actingAs($admin)
        ->get('http://admin.regstats.test/admin/events/'.((string) Str::ulid()).'/registration-stats')
        ->assertForbidden();
});

it('returns status counts and per-type sold/quota data scoped to the event', function (): void {
    [, $admin] = registrationStatsOperator();

    $this->withBrand();
    $eventId = (string) Str::ulid();
    $otherEventId = (string) Str::ulid();

    $quota = Quota::factory()->withCapacity(10)->consumed(3)->create();

    $type = RegistrationType::factory()->forEvent($eventId)->create(['name' => 'Standard']);
    $type->quotas()->attach($quota);

    Registration::factory()->forType($type)->count(2)->create(['status' => RegistrationStatus::Confirmed]);
    Registration::factory()->forType($type)->create(['status' => RegistrationStatus::Submitted]);
    Registration::factory()->forType($type)->create(['status' => RegistrationStatus::Cancelled]);

    // A registration type belonging to a different event must not leak in.
    $otherType = RegistrationType::factory()->forEvent($otherEventId)->create();
    Registration::factory()->forType($otherType)->create(['status' => RegistrationStatus::Confirmed]);

    $response = $this->actingAs($admin)
        ->get("http://admin.regstats.test/admin/events/{$eventId}/registration-stats")
        ->assertOk();

    $response->assertJson([
        'brandId' => $type->brand_id,
        'counts' => [
            'submitted' => 1,
            'approved' => 0,
            'rejected' => 0,
            'confirmed' => 2,
            'cancelled' => 1,
        ],
    ]);

    // "Sold" = submitted + confirmed (still holding a quota slot); the
    // cancelled registration released its slot back (ReleasesQuotas).
    $response->assertJsonFragment([
        'id' => $type->id,
        'name' => 'Standard',
        'sold' => 3,
        'capacity' => 10,
        'remaining' => 7,
    ]);
});

it('reports null capacity/remaining for a type with no quota attached', function (): void {
    [, $admin] = registrationStatsOperator();

    $this->withBrand();
    $eventId = (string) Str::ulid();

    $type = RegistrationType::factory()->forEvent($eventId)->create(['name' => 'Unlimited']);
    Registration::factory()->forType($type)->create(['status' => RegistrationStatus::Confirmed]);

    $this->actingAs($admin)
        ->get("http://admin.regstats.test/admin/events/{$eventId}/registration-stats")
        ->assertOk()
        ->assertJsonFragment([
            'id' => $type->id,
            'name' => 'Unlimited',
            'sold' => 1,
            'capacity' => null,
            'remaining' => null,
        ]);
});

it('tells the event desk why a type is not offered, when it opens and where to edit it (#405)', function (): void {
    [, $admin] = registrationStatsOperator();

    $this->withBrand();
    $eventId = (string) Str::ulid();

    $link = RegistrationType::factory()->forEvent($eventId)->visibility(RegistrationVisibility::Link)->create();
    $ended = RegistrationType::factory()->forEvent($eventId)->salesWindow(end: now()->subDay()->toDateTimeString())->create();
    $soon = RegistrationType::factory()->forEvent($eventId)->salesWindow(start: now()->addDay()->toDateTimeString())->create();
    $open = RegistrationType::factory()->forEvent($eventId)->create();

    $rows = collect($this->actingAs($admin)
        ->get("http://admin.regstats.test/admin/events/{$eventId}/registration-stats")
        ->assertOk()
        ->json('types'))->keyBy('id');

    expect($rows[$link->id]['offer'])->toBe('link')
        ->and($rows[$ended->id]['offer'])->toBe('ended')
        ->and($rows[$soon->id]['offer'])->toBe('not_yet')
        ->and($rows[$soon->id]['salesStart'])->toBe($soon->sales_start->toIso8601String())
        ->and($rows[$open->id]['offer'])->toBe('offered')
        ->and($rows[$open->id]['salesStart'])->toBeNull()
        ->and($rows[$link->id]['editUrl'])->toEndWith('/admin/registration-types/'.$link->id.'/edit');
});

it('reads a two-quota type by its tightest quota instead of summing the quotas (#92)', function (): void {
    [, $admin] = registrationStatsOperator();

    $this->withBrand();
    $eventId = (string) Str::ulid();

    $hall = Quota::factory()->withCapacity(100)->consumed(2)->create();
    $tier = Quota::factory()->withCapacity(5)->consumed(2)->create();

    $type = RegistrationType::factory()->forEvent($eventId)->create();
    $type->quotas()->attach([$hall->id, $tier->id]);

    Registration::factory()->forType($type)->count(2)->create(['status' => RegistrationStatus::Confirmed]);
    Registration::factory()->forType($type)->create(['status' => RegistrationStatus::Cancelled]);

    $this->actingAs($admin)
        ->get("http://admin.regstats.test/admin/events/{$eventId}/registration-stats")
        ->assertOk()
        ->assertJsonFragment([
            'id' => $type->id,
            'sold' => 2,
            'capacity' => 5,
            'remaining' => 3,
        ]);
});

it('builds the sales curve per day in the brand timezone with gaps filled and a running total (#92)', function (): void {
    [, $admin] = registrationStatsOperator();

    $brand = $this->withBrand();
    BrandMailSettings::factory()->create(['brand_id' => $brand->id, 'timezone' => 'Europe/Berlin']);
    Carbon::setTestNow('2026-03-13 10:00:00');
    $eventId = (string) Str::ulid();

    $type = RegistrationType::factory()->forEvent($eventId)->create();

    // 23:30 UTC on the 10th is 00:30 on the 11th in Berlin (UTC+1).
    foreach (['2026-03-10 22:30:00', '2026-03-10 23:30:00', '2026-03-12 08:00:00'] as $at) {
        Registration::factory()->forType($type)->create([
            'status' => RegistrationStatus::Confirmed,
            'confirmed_at' => Carbon::parse($at, 'UTC'),
        ]);
    }
    // Not confirmed: never on the curve.
    Registration::factory()->forType($type)->create(['status' => RegistrationStatus::Submitted]);

    $curve = $this->actingAs($admin)
        ->get("http://admin.regstats.test/admin/events/{$eventId}/registration-stats")
        ->assertOk()
        ->json('salesCurve');

    expect($curve['timezone'])->toBe('Europe/Berlin')
        ->and($curve['days'])->toBe([
            ['date' => '2026-03-10', 'count' => 1, 'total' => 1],
            ['date' => '2026-03-11', 'count' => 1, 'total' => 2],
            ['date' => '2026-03-12', 'count' => 1, 'total' => 3],
            ['date' => '2026-03-13', 'count' => 0, 'total' => 3],
        ]);

    Carbon::setTestNow();
});

it('starts the curve at the first sales window and leaves it empty before the first sale (#92)', function (): void {
    [, $admin] = registrationStatsOperator();

    $this->withBrand();
    Carbon::setTestNow('2026-03-13 10:00:00');
    $eventId = (string) Str::ulid();

    $type = RegistrationType::factory()->forEvent($eventId)->salesWindow(start: '2026-03-11 12:00:00')->create();

    $url = "http://admin.regstats.test/admin/events/{$eventId}/registration-stats";

    expect($this->actingAs($admin)->get($url)->assertOk()->json('salesCurve.days'))->toBe([]);

    $this->withBrand();
    Registration::factory()->forType($type)->create([
        'status' => RegistrationStatus::Confirmed,
        'confirmed_at' => Carbon::parse('2026-03-12 09:00:00', 'UTC'),
    ]);

    $days = $this->actingAs($admin)->get($url)->assertOk()->json('salesCurve.days');

    expect(collect($days)->pluck('date')->all())->toBe(['2026-03-11', '2026-03-12', '2026-03-13'])
        ->and(collect($days)->pluck('total')->all())->toBe([0, 1, 1]);

    Carbon::setTestNow();
});

it('reads a row ticket type as rows, people and seats, its bar in seats (#611)', function (): void {
    [, $admin] = registrationStatsOperator();

    $this->withBrand();
    $eventId = (string) Str::ulid();

    // Two rows held (10 and 8 seats) on a 40-seat quota shared with singles.
    $quota = Quota::factory()->withCapacity(40)->consumed(20)->create();

    $rows = RegistrationType::factory()->forEvent($eventId)->rowTicket(admissions: 6, min: 6, max: 10)->create(['name' => 'Clan row']);
    $rows->quotas()->attach($quota);
    $singles = RegistrationType::factory()->forEvent($eventId)->create(['name' => 'Single']);
    $singles->quotas()->attach($quota);

    Registration::factory()->forType($rows)->quotaUnits(10)->create(['status' => RegistrationStatus::Confirmed]);
    Registration::factory()->forType($rows)->quotaUnits(8)->create(['status' => RegistrationStatus::Submitted]);
    Registration::factory()->forType($rows)->quotaUnits(10)->create(['status' => RegistrationStatus::Cancelled]);
    Registration::factory()->forType($singles)->quantity(2)->create(['status' => RegistrationStatus::Confirmed]);

    $types = collect($this->actingAs($admin)
        ->get("http://admin.regstats.test/admin/events/{$eventId}/registration-stats")
        ->assertOk()
        ->json('types'))->keyBy('name');

    expect($types['Clan row'])->toMatchArray([
        'sold' => 18,
        'capacity' => 40,
        'remaining' => 20,
        'row' => ['rows' => 2, 'people' => 12, 'seats' => 18],
    ])
        ->and($types['Single'])->toMatchArray(['sold' => 2, 'row' => null]);
});
