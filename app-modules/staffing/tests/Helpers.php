<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Staffing\Actions\CreateShift;
use Konventix\Staffing\Actions\CreateTeam;
use Konventix\Staffing\Actions\PublishShift;
use Konventix\Staffing\Data\ShiftInput;
use Konventix\Staffing\Enums\Permission as StaffingPermission;
use Konventix\Staffing\Models\EventSummary;
use Konventix\Staffing\Models\Shift;
use Konventix\Staffing\Models\ShiftRole;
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
        'name' => 'Staffing Admin',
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
