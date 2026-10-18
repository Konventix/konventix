<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Staffing\Actions\CancelShift;
use Konventix\Staffing\Actions\CreateShift;
use Konventix\Staffing\Actions\CreateTeam;
use Konventix\Staffing\Actions\PublishShift;
use Konventix\Staffing\Models\StafferMembership;
use Konventix\Staffing\Models\StafferProfile;
use Konventix\Staffing\Queries\AssignableMembersQuery;
use Konventix\Staffing\Queries\RosterQuery;
use Konventix\Staffing\Queries\StaffingEventsQuery;

/**
 * The reads of the Staffing console (ADR-0015 "Reads", addendum §5): the
 * event chooser, the assign picker's member search and the roster's team
 * builder are Queries; the viewer-wide UI flags follow the Actions'
 * capabilities (R3); the nav entry follows the chooser's Query.
 */
it('counts teams and published, live shifts per event in one query and narrows to the given brands', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $lead] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $make = fn (string $start, string $end) => app(CreateShift::class)->handle($summary, $team, staffingInput($team->id, $start, $end));
    app(PublishShift::class)->handle($make('2026-11-20T16:00:00', '2026-11-20T17:00:00'));
    $make('2026-11-20T17:00:00', '2026-11-20T18:00:00');
    app(CancelShift::class)->handle(app(PublishShift::class)->handle($make('2026-11-20T18:00:00', '2026-11-20T19:00:00')), actorUserId: null);
    $other = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'rq-other']);
    staffingConsoleSignIn($operator, $lead);
    $dispatcher = app(ActionDispatcher::class);

    $row = $dispatcher->query(StaffingEventsQuery::class, [$brand->getKey()])->sole();

    expect((int) $row->getAttribute('teams_count'))->toBe(1)
        ->and((int) $row->getAttribute('shifts_count'))->toBe(1)
        ->and($dispatcher->query(StaffingEventsQuery::class, [$other->getKey()])->count())->toBe(0)
        ->and($dispatcher->query(StaffingEventsQuery::class, [])->count())->toBe(0);
});

it('refuses the read Queries without their capability, logged', function (string $query, array $arguments): void {
    Log::spy();
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $nobody] = staffingConsoleOperator($brand, ['platform.access-admin']);
    staffingConsoleSignIn($operator, $nobody);
    $arguments = array_map(fn ($argument) => $argument === 'brand' ? $brand->getKey() : $argument, $arguments);

    expect(fn () => app(ActionDispatcher::class)->query($query, ...$arguments))->toThrow(AuthorizationDenied::class);
    assertAuthorizationDeniedLogged($query);
})->with([
    'chooser' => [StaffingEventsQuery::class, [['x']]],
    'members' => [AssignableMembersQuery::class, ['brand', 'ada']],
]);

it('finds the brand\'s members by name, handle or email, escapes LIKE metacharacters and never returns email', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $lead] = staffingConsoleOperator($brand);
    $foreign = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'am-foreign']);
    $member = fn (string $name, string $username, string $email, Brand $of): StafferProfile => tap(
        StafferProfile::query()->create(['id' => (string) Str::ulid(), 'display_name' => $name, 'username' => $username, 'email' => $email]),
        fn (StafferProfile $profile) => (new StafferMembership(['user_id' => $profile->id]))->forceFill(['brand_id' => $of->getKey()])->save(),
    );
    $ada = $member('Ada Lovelace', 'ada', 'countess@example.test', $brand);
    $odd = $member('100% a_b', 'odd', 'odd@example.test', $brand);
    $member('Ada Stranger', 'adastranger', 'stranger@example.test', $foreign);
    staffingConsoleSignIn($operator, $lead);
    $dispatcher = app(ActionDispatcher::class);
    $ids = fn (string $term): array => $dispatcher->query(AssignableMembersQuery::class, $brand->getKey(), $term)->get()->pluck('id')->all();

    expect($ids('ada'))->toBe([$ada->id])
        ->and($ids('countess'))->toBe([$ada->id])
        ->and($ids('%'))->toBe([$odd->id])
        ->and($ids('a_b'))->toBe([$odd->id])
        ->and($ids(''))->toBe([]);
});

it('builds the roster\'s teams by name with their shift counts, pinned to the event', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $lead] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $other = staffingSummary();
    $bar = app(CreateTeam::class)->handle($summary, 'Bar', null, false);
    app(CreateTeam::class)->handle($summary, 'Door', null, false);
    app(CreateTeam::class)->handle($other, 'Elsewhere', null, false);
    app(CreateShift::class)->handle($summary, $bar, staffingInput($bar->id));
    staffingConsoleSignIn($operator, $lead);

    $teams = app(ActionDispatcher::class)->query(RosterQuery::class, $summary)->get();

    expect($teams->pluck('name')->all())->toBe(['Bar', 'Door'])
        ->and((int) $teams->first()->getAttribute('shifts_count'))->toBe(1);
});

it('derives the roster flags from the Actions\' capabilities', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $lead] = staffingConsoleOperator($brand);
    $helper = brandConsoleUser($brand, ['platform.access-admin', 'staffing.view-roster', 'staffing.claim-own-shifts']);
    $planner = brandConsoleUser($brand, ['platform.access-admin', 'staffing.view-roster', 'staffing.manage-shifts']);
    $summary = staffingSummary();
    $url = "http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing";
    $flags = fn ($user, array $expected) => $this->actingAs($user)->get($url)->assertInertia(function ($page) use ($expected): void {
        foreach ($expected as $flag => $value) {
            $page->where("roster.can.{$flag}", $value);
        }
    });

    $flags($lead, ['manageTeams' => true, 'manageShifts' => true, 'manageShiftRoles' => true, 'manageAssignments' => true, 'claimOwnShifts' => true]);
    $flags($helper, ['manageTeams' => false, 'manageShifts' => false, 'manageShiftRoles' => false, 'manageAssignments' => false, 'claimOwnShifts' => true]);
    $flags($planner, ['manageTeams' => false, 'manageShifts' => true, 'manageShiftRoles' => false, 'manageAssignments' => false, 'claimOwnShifts' => false]);
});

it('derives the teams page flag from CreateTeam', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $lead] = staffingConsoleOperator($brand);
    $helper = brandConsoleUser($brand, ['platform.access-admin', 'staffing.view-roster', 'staffing.claim-own-shifts']);
    $summary = staffingSummary();
    $url = "http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/teams";

    $this->actingAs($lead)->get($url)->assertInertia(fn ($page) => $page->where('canManageTeams', true));
    $this->actingAs($helper)->get($url)->assertInertia(fn ($page) => $page->where('canManageTeams', false));
});

it('shows Staffing in the admin navigation only to people who may open the chooser', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $lead] = staffingConsoleOperator($brand);
    [, $nobody] = staffingConsoleOperator($brand, ['platform.access-admin']);
    $modules = fn () => app(NavigationRegistry::class)->visible(NavigationItem::AREA_ADMIN)->pluck('module')->all();

    staffingConsoleSignIn($operator, $lead);
    expect($modules())->toContain('staffing');

    staffingConsoleSignIn($operator, $nobody);
    expect($modules())->not->toContain('staffing');
});
