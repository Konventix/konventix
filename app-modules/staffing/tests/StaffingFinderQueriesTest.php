<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Staffing\Actions\ClaimShiftRole;
use Konventix\Staffing\Actions\CreateShift;
use Konventix\Staffing\Actions\CreateTeam;
use Konventix\Staffing\Queries\AssignmentsQuery;
use Konventix\Staffing\Queries\EventSummaryQuery;
use Konventix\Staffing\Queries\ShiftRolesQuery;
use Konventix\Staffing\Queries\ShiftsQuery;
use Konventix\Staffing\Queries\TeamsQuery;

/**
 * The row loaders of the console (ADR-0015 "Reads"): the brand list handed to
 * the Query is the row authorization, an empty list reads nothing, and the
 * capability is `view-roster`.
 */
it('narrows the event, team and shift finders to the brands they are given', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $lead] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    app(CreateShift::class)->handle($summary, $team, staffingInput($team->id));
    $other = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'fq-other']);

    staffingConsoleSignIn($operator, $lead);
    $dispatcher = app(ActionDispatcher::class);

    foreach ([EventSummaryQuery::class, TeamsQuery::class, ShiftsQuery::class] as $query) {
        expect($dispatcher->query($query, [$brand->getKey()])->count())->toBe(1, $query)
            ->and($dispatcher->query($query, [$other->getKey()])->count())->toBe(0, $query)
            ->and($dispatcher->query($query, [])->count())->toBe(0, $query);
    }
});

it('refuses the finder Queries without view-roster, logged', function (string $query): void {
    Log::spy();
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $nobody] = staffingConsoleOperator($brand, ['platform.access-admin']);
    staffingConsoleSignIn($operator, $nobody);

    expect(fn () => app(ActionDispatcher::class)->query($query, [$brand->getKey()]))->toThrow(AuthorizationDenied::class);
    assertAuthorizationDeniedLogged($query);
})->with([EventSummaryQuery::class, TeamsQuery::class, ShiftsQuery::class, ShiftRolesQuery::class, AssignmentsQuery::class]);

it('narrows the role and assignment finders to the brands they are given', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $lead] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $role = staffingPublishedRole($summary);
    app(ClaimShiftRole::class)->handle($role, (string) Str::ulid());
    $other = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'fq-other-2']);

    staffingConsoleSignIn($operator, $lead);
    $dispatcher = app(ActionDispatcher::class);

    foreach ([ShiftRolesQuery::class, AssignmentsQuery::class] as $query) {
        expect($dispatcher->query($query, [$brand->getKey()])->count())->toBe(1, $query)
            ->and($dispatcher->query($query, [$other->getKey()])->count())->toBe(0, $query)
            ->and($dispatcher->query($query, [])->count())->toBe(0, $query);
    }
});
