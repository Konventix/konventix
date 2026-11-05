<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Events\EventDaysChanged;
use Konventix\Event\Events\EventPublished;
use Konventix\Event\Models\Event;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Staffing\Actions\CreateShift;
use Konventix\Staffing\Actions\CreateTeam;
use Konventix\Staffing\Actions\PublishShift;
use Konventix\Staffing\Data\ShiftInput;
use Konventix\Staffing\Enums\Permission as StaffingPermission;
use Konventix\Staffing\Models\EventSummary;
use Konventix\Staffing\Models\Shift;
use Konventix\Staffing\Models\ShiftRole;
use Konventix\Staffing\Models\StafferMembership;
use Konventix\Staffing\Models\StafferProfile;
use Konventix\Staffing\Models\Team;
use Spatie\Permission\PermissionRegistrar;

/**
 * An event read model in the current brand: Fri 20 Nov 15:00 to Sun 22 Nov
 * 11:00 (stored as given, UTC), Europe/Berlin, two programme days.
 */
function staffingSummary(): EventSummary
{
    $summary = new EventSummary([
        'event_id' => (string) Str::ulid(), 'name' => 'Kon Fest', 'slug' => 'kon-fest', 'timezone' => 'Europe/Berlin',
        'starts_at' => '2026-11-20 15:00:00', 'ends_at' => '2026-11-22 11:00:00',
        'days' => [['day_id' => 'd1', 'date' => '2026-11-20', 'sequence' => 1, 'label' => 'Fr'], ['day_id' => 'd2', 'date' => '2026-11-21', 'sequence' => 2, 'label' => 'Sa']],
    ]);
    $summary->save();

    return $summary;
}

/**
 * @param  list<array<string, mixed>>|null  $roles
 */
function staffingInput(string $teamId, string $start = '2026-11-20T18:00:00', string $end = '2026-11-20T22:00:00', ?array $roles = null): ShiftInput
{
    return ShiftInput::from([
        'teamId' => $teamId, 'title' => 'Evening door', 'startsAt' => $start, 'endsAt' => $end,
        'roles' => $roles ?? [['name' => 'Scanner', 'admissionRole' => 'crew', 'requiredHeadcount' => 2]],
    ]);
}

/**
 * A role on a published shift of a fresh team; the team opts into approval on request.
 */
function staffingTestRole(bool $requiresApproval = false, int $headcount = 1): ShiftRole
{
    $team = Team::factory()->when($requiresApproval, fn ($f) => $f->requiringApproval())->create();
    $shift = Shift::factory()->forTeam($team)->create();

    return ShiftRole::factory()->forShift($shift)->needing($headcount)->create();
}

/**
 * The operator that owns `$brand`, given an admin host and a user holding
 * the given capabilities on it, granted the way `permissions:sync`
 * materialises them — `agendaAdminOperator()`'s shape, with every Staffing
 * capability as the default.
 *
 * Pass `$operator` for somebody else's installation. The host defaults to one
 * distinct from every other module's: `operators.admin_host` is unique.
 *
 * @param  list<string>|null  $permissions
 * @return array{0: Operator, 1: User}
 */
function staffingConsoleOperator(Brand $brand, ?array $permissions = null, ?Operator $operator = null, string $host = 'admin.staffing.test'): array
{
    $permissions ??= ['platform.access-admin', ...array_map(static fn (StaffingPermission $case): string => $case->value, StaffingPermission::cases())];

    $operator ??= Operator::query()->findOrFail($brand->operator_id);
    $operator->forceFill(['admin_host' => $host])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create([
        'name' => 'Staffing Admin '.Str::lower(Str::random(6)),
        'guard_name' => 'web',
        'brand_id' => $operator->getKey(),
    ]);
    $role->givePermissionTo($permissions);

    $admin = User::factory()->create();
    $admin->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    return [$operator, $admin];
}

/**
 * The one role of a fresh published shift on a fresh team of `$summary`.
 */
function staffingPublishedRole(EventSummary $summary, bool $requiresApproval = false, int $headcount = 2): ShiftRole
{
    $team = app(CreateTeam::class)->handle($summary, 'Entrance '.Str::random(4), null, $requiresApproval);
    $shift = app(PublishShift::class)->handle(app(CreateShift::class)->handle($summary, $team, staffingInput($team->id, roles: [
        ['name' => 'Scanner', 'admissionRole' => 'crew', 'requiredHeadcount' => $headcount],
    ])));

    return $shift->shiftRoles()->firstOrFail();
}

/**
 * A published event of `$brand` with Staffing's summary projected from the
 * events Event announces — `agendaPublishedEvent()`'s shape: Fri 20 Nov
 * 10:00 to Sat 21 Nov 18:00, Europe/Berlin, two programme days. Tests may
 * reach into Event's model and factory; ADR-0004 binds `src/` only.
 */
function staffingPublishedEvent(Brand $brand, string $timezone = 'Europe/Berlin'): Event
{
    $event = Event::factory()->published()->create([
        'name' => 'Staffing Testcon',
        'slug' => 'staffing-testcon',
        'starts_at' => '2026-11-20 10:00:00',
        'ends_at' => '2026-11-21 18:00:00',
        'timezone' => $timezone,
    ]);

    event(new EventCreated(
        eventId: $event->getKey(),
        brandId: $brand->getKey(),
        slug: $event->slug,
        name: $event->name,
        startsAt: '2026-11-20 10:00:00',
        endsAt: '2026-11-21 18:00:00',
        timezone: $timezone,
        predecessorEventId: null,
    ));

    event(new EventDaysChanged(
        eventId: $event->getKey(),
        brandId: $brand->getKey(),
        days: [
            ['day_id' => (string) Str::ulid(), 'date' => '2026-11-20', 'sequence' => 1, 'label' => 'Freitag'],
            ['day_id' => (string) Str::ulid(), 'date' => '2026-11-21', 'sequence' => 2, 'label' => 'Samstag'],
        ],
    ));

    event(new EventPublished(
        eventId: $event->getKey(),
        brandId: $brand->getKey(),
        publishedAt: '2026-09-01 12:00:00',
    ));

    return $event;
}

/**
 * Dispatches `$action` as a signed-in person who holds no capability and
 * asserts the whole refusal (ADR-0015 "Denials"): `AuthorizationDenied`, the
 * audited `authorization.denied` row carrying the Action's class and
 * capability with the person as actor, and the `authorization.denied`
 * WARNING log record (the log is spied from the start of this helper).
 */
function staffingAssertDenied(string $action, mixed ...$arguments): void
{
    Log::spy();

    $user = User::factory()->create();
    test()->actingAs($user);

    expect(fn () => app(ActionDispatcher::class)->dispatch($action, ...$arguments))->toThrow(AuthorizationDenied::class);

    $audit = DB::table('audit_log_entries')
        ->where('action', 'authorization.denied')
        ->where('actor_id', (string) $user->getKey())
        ->get()
        ->first(fn (object $row): bool => (json_decode((string) $row->context, true)['action'] ?? null) === $action);

    expect($audit)->not->toBeNull()
        ->and($audit->actor_type)->toBe('user')
        ->and(json_decode((string) $audit->context, true)['capability'])->toBe($action::capability()->value);

    assertAuthorizationDeniedLogged($action);
}

/**
 * What the console middleware does for a request, for tests that dispatch
 * without going through HTTP: the operator's team for the permission
 * lookup, the person signed in, the console scope resolved (pass
 * `$resolveScope: false` for a request that never resolved one).
 */
function staffingConsoleSignIn(Operator $operator, User $user, bool $resolveScope = true): void
{
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());
    $registrar->forgetCachedPermissions();

    test()->actingAs($user->fresh());

    if ($resolveScope) {
        app(ConsoleScope::class)->resolve($operator, $user);
    }
}

/**
 * A token API world for Staffing (#659): an operator with an API host and a
 * token holding `$permissions` (every Staffing capability by default), the
 * brand `sxlan` with the module on, a published event of it, and a member who
 * can be assigned. Helper names are prefixed `staffingApi`: Pest helpers are
 * process-global (.ai/rules/tests.md).
 *
 * @param  list<string>|null  $permissions
 * @return array{secret: string, brand: Brand, event: Event, member: string}
 */
function staffingApiWorld(?array $permissions = null): array
{
    $permissions ??= array_map(static fn (StaffingPermission $case): string => $case->value, StaffingPermission::cases());
    [$operator, , $secret] = apiTokenFor($permissions);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    app(BrandContext::class)->set($brand);
    test()->activateModule('staffing', $brand);
    $event = staffingPublishedEvent($brand);
    $member = (string) Str::ulid();
    StafferProfile::query()->create(['id' => $member, 'display_name' => 'Mia Crew', 'username' => 'mia', 'email' => 'mia@example.test']);
    StafferMembership::query()->create(['user_id' => $member]);

    return ['secret' => $secret, 'brand' => $brand, 'event' => $event, 'member' => $member];
}

function staffingApiPath(Event $event, string $tail, string $brand = 'sxlan'): string
{
    return apiUrl("brands/{$brand}/events/{$event->getKey()}/staffing/{$tail}");
}

/**
 * A team with one published shift of two scanner slots, as the console would
 * leave it, in the world's event.
 *
 * @return array{team: Team, shift: Shift, role: ShiftRole}
 */
function staffingApiPublishedShift(Event $event, bool $requiresApproval = false): array
{
    $summary = EventSummary::query()->where('event_id', $event->getKey())->sole();
    $team = app(CreateTeam::class)->handle($summary, 'Door '.Str::random(4), null, $requiresApproval);
    $shift = app(PublishShift::class)->handle(app(CreateShift::class)->handle($summary, $team, staffingInput($team->id)));

    return ['team' => $team, 'shift' => $shift, 'role' => $shift->shiftRoles()->firstOrFail()];
}

/**
 * The `staffing.*` audit entries written so far, by action.
 *
 * @return list<string>
 */
function staffingApiAudited(): array
{
    return DB::table('audit_log_entries')->where('action', 'like', 'staffing.%')->orderBy('occurred_at')->orderBy('id')->pluck('action')->all();
}
