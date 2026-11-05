<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Staffing\Models\CrewMember;
use Konventix\Staffing\Models\CrewTeamMembership;
use Konventix\Staffing\Models\EventSummary;
use Konventix\Staffing\Models\Shift;
use Konventix\Staffing\Models\StafferProfile;
use Konventix\Staffing\Models\Team;

/**
 * Teams, shifts and crew members in the console search (#677, D-SRC-06/09):
 * each read through the finder Query of its own page (`view-roster`), in the
 * brands the person reaches, linked to the event's page.
 */

/** @return array{0: Brand, 1: Brand, 2: Operator, 3: object} two brands of one operator with Staffing on, and its admin */
function staffingSearchWorld(?array $permissions = null): array
{
    $a = Brand::factory()->create(['slug' => 'stf-search-a', 'name' => 'Alpha']);
    $b = Brand::factory()->create(['slug' => 'stf-search-b', 'name' => 'Beta', 'operator_id' => $a->operator_id]);

    foreach ([$a, $b] as $brand) {
        test()->activateModule('staffing', $brand);
    }

    [$operator, $admin] = staffingConsoleOperator($a, $permissions);

    return [$a, $b, $operator, $admin];
}

function staffingSearchEvent(Brand $brand, string $name): EventSummary
{
    app(BrandContext::class)->set($brand);

    $summary = new EventSummary([
        'event_id' => (string) Str::ulid(), 'name' => $name, 'slug' => Str::slug($name).'-'.Str::lower(Str::random(4)), 'timezone' => 'Europe/Berlin',
        'starts_at' => '2026-11-20 15:00:00', 'ends_at' => '2026-11-22 11:00:00',
        'days' => [['day_id' => 'd1', 'date' => '2026-11-20', 'sequence' => 1, 'label' => 'Fr']],
    ]);
    $summary->save();

    return $summary;
}

function staffingSearchTeam(Brand $brand, EventSummary $event, string $name, ?string $area = null): Team
{
    app(BrandContext::class)->set($brand);

    return Team::factory()->forEvent($event->event_id)->create(['name' => $name, 'area' => $area]);
}

function staffingSearchCrew(Brand $brand, EventSummary $event, string $displayName, string $username, ?Team $team = null, ?string $function = null): CrewMember
{
    app(BrandContext::class)->set($brand);

    $profile = StafferProfile::factory()->create(['display_name' => $displayName, 'username' => $username, 'email' => "{$username}@example.test"]);
    $member = CrewMember::factory()->forEvent($event->event_id)->create(['user_id' => $profile->id]);

    if ($team !== null) {
        CrewTeamMembership::factory()->create(['crew_member_id' => $member->id, 'team_id' => $team->id, 'function' => $function]);
    }

    return $member;
}

/** @return array<string, mixed> */
function staffingSearchJson(object $user, Operator $operator, string $query, array $session = []): array
{
    $json = test()->actingAs($user)->withSession($session)
        ->postJson("http://{$operator->admin_host}/admin/search/results", searchRequestBody($query))
        ->assertOk()
        ->json();
    app()->forgetScopedInstances();

    return $json;
}

/** @return list<array<string, mixed>> */
function staffingSearchRows(array $answer, string $type): array
{
    foreach ($answer['groups'] as $group) {
        if ($group['type'] === $type) {
            return $group['results'];
        }
    }

    return [];
}

/** @return list<string> */
function staffingSearchTitles(array $answer, string $type): array
{
    return array_column(staffingSearchRows($answer, $type), 'title');
}

it('finds a team by name or area and shows its event', function (): void {
    [$a, , $operator, $admin] = staffingSearchWorld();
    $event = staffingSearchEvent($a, 'Summer LAN');
    $team = staffingSearchTeam($a, $event, 'Entrance crew', 'front-of-house');

    foreach (['entrance', 'front-of'] as $term) {
        expect(staffingSearchTitles(staffingSearchJson($admin, $operator, "q={$term}"), 'staffing-team'))->toBe(['Entrance crew']);
    }

    expect(staffingSearchRows(staffingSearchJson($admin, $operator, 'q=entrance'), 'staffing-team')[0])->toMatchArray([
        'id' => $team->getKey(),
        'title' => 'Entrance crew',
        'subtitle' => 'Summer LAN · front-of-house',
        'url' => "/admin/events/{$event->event_id}/staffing/teams",
        'personal' => false,
    ]);
});

it('finds a shift by title and tells its state, event and team apart without a time', function (): void {
    [$a, , $operator, $admin] = staffingSearchWorld();
    $event = staffingSearchEvent($a, 'Summer LAN');
    $team = staffingSearchTeam($a, $event, 'Bar team');
    app(BrandContext::class)->set($a);
    $shift = Shift::factory()->forTeam($team)->create(['title' => 'Late bar']);
    Shift::factory()->forTeam($team)->unpublished()->create(['title' => 'Late teardown']);
    Shift::factory()->forTeam($team)->create(['title' => 'Late cleanup', 'cancelled_at' => now()]);

    $rows = staffingSearchRows(staffingSearchJson($admin, $operator, 'q=late'), 'staffing-shift');
    $byTitle = array_column($rows, null, 'title');

    expect(array_keys($byTitle))->toEqualCanonicalizing(['Late bar', 'Late teardown', 'Late cleanup'])
        ->and($byTitle['Late bar'])->toMatchArray([
            'id' => $shift->getKey(),
            'subtitle' => 'Summer LAN · Bar team',
            'badge' => 'Published',
            'badgeState' => 'ok',
            'url' => "/admin/events/{$event->event_id}/staffing",
            'personal' => false,
        ])
        ->and($byTitle['Late teardown']['badge'])->toBe('Draft')
        ->and($byTitle['Late cleanup']['badge'])->toBe('Called off')
        ->and($byTitle['Late cleanup']['badgeState'])->toBe('danger');

    // No row carries a day or a time.
    expect(json_encode($rows))->not->toContain('2026')->not->toContain('starts');
});

it('finds crew by name or username, marks them personal and never searches the e-mail', function (): void {
    [$a, , $operator, $admin] = staffingSearchWorld();
    $event = staffingSearchEvent($a, 'Summer LAN');
    $team = staffingSearchTeam($a, $event, 'Stage crew');
    $member = staffingSearchCrew($a, $event, 'Mara Lindqvist', 'maralq', $team, 'Lead');

    foreach (['lindqvist', 'maralq', '@maralq'] as $term) {
        expect(staffingSearchTitles(staffingSearchJson($admin, $operator, 'q='.urlencode($term)), 'staffing-crew'))->toBe(['Mara Lindqvist']);
    }

    // The matrix shows no address, so the search does not match one.
    expect(staffingSearchRows(staffingSearchJson($admin, $operator, 'q='.urlencode('maralq@example')), 'staffing-crew'))->toBe([]);

    expect(staffingSearchRows(staffingSearchJson($admin, $operator, 'q=lindqvist'), 'staffing-crew')[0])->toMatchArray([
        'id' => $member->getKey(),
        'title' => 'Mara Lindqvist',
        'subtitle' => '@maralq · Summer LAN · Stage crew (Lead)',
        'url' => "/admin/events/{$event->event_id}/staffing/crew",
        'personal' => true,
    ]);

    $entries = DB::table('audit_log_entries')->where('action', 'platform.console-search')->get();
    expect($entries)->toHaveCount(4)
        ->and(json_decode((string) $entries->first()->context, true))->toMatchArray(['personal_count' => 1])
        ->and(json_encode(DB::table('audit_log_entries')->get()))->not->toContain('lindqvist');
});

it('gives a person without the capability no group and no error', function (): void {
    [$a, , $operator, $admin] = staffingSearchWorld(['platform.access-admin']);
    $event = staffingSearchEvent($a, 'Summer LAN');
    $team = staffingSearchTeam($a, $event, 'Hidden team');
    app(BrandContext::class)->set($a);
    Shift::factory()->forTeam($team)->create(['title' => 'Hidden shift']);
    staffingSearchCrew($a, $event, 'Hidden Person', 'hiddenp');

    $answer = staffingSearchJson($admin, $operator, 'q=hidden');

    expect($answer['groups'])->toBe([])
        ->and($answer['incomplete'])->toBeFalse()
        ->and(DB::table('audit_log_entries')->where('action', 'platform.console-search')->count())->toBe(0);
});

it('stays inside the brands in reach and the picked brand, even for identical names', function (): void {
    [$a, $b, $operator, $admin] = staffingSearchWorld();
    $foreign = Brand::factory()->create(['slug' => 'stf-search-foreign', 'operator_id' => Operator::factory()]);
    $this->activateModule('staffing', $foreign);

    $ids = [];

    foreach ([$a, $b, $foreign] as $brand) {
        $event = staffingSearchEvent($brand, 'Twin LAN');
        $team = staffingSearchTeam($brand, $event, 'Twin team');
        app(BrandContext::class)->set($brand);
        Shift::factory()->forTeam($team)->create(['title' => 'Twin shift']);
        $crew = staffingSearchCrew($brand, $event, 'Twin Person', 'twin'.Str::lower(Str::random(4)));
        $ids[$brand->slug] = [$team->getKey(), $crew->getKey()];
    }

    $answer = staffingSearchJson($admin, $operator, 'q=twin');

    foreach (['staffing-team', 'staffing-shift', 'staffing-crew'] as $type) {
        expect(staffingSearchRows($answer, $type))->toHaveCount(2);
    }

    expect(array_column(staffingSearchRows($answer, 'staffing-team'), 'id'))->toEqualCanonicalizing([$ids['stf-search-a'][0], $ids['stf-search-b'][0]]);

    $picked = staffingSearchJson($admin, $operator, 'q=twin&scope=brand', [ConsoleSelection::SESSION_BRAND => $b->getKey()]);
    expect(array_column(staffingSearchRows($picked, 'staffing-team'), 'id'))->toBe([$ids['stf-search-b'][0]])
        ->and(array_column(staffingSearchRows($picked, 'staffing-crew'), 'id'))->toBe([$ids['stf-search-b'][1]])
        ->and(staffingSearchRows($picked, 'staffing-shift'))->toHaveCount(1);
});

it('narrows all three to the picked event', function (): void {
    [$a, , $operator, $admin] = staffingSearchWorld();
    $first = staffingSearchEvent($a, 'First LAN');
    $second = staffingSearchEvent($a, 'Second LAN');

    foreach ([$first, $second] as $event) {
        $team = staffingSearchTeam($a, $event, "Pick team {$event->name}");
        app(BrandContext::class)->set($a);
        Shift::factory()->forTeam($team)->create(['title' => "Pick shift {$event->name}"]);
        staffingSearchCrew($a, $event, "Pick Person {$event->name}", 'pick'.Str::lower(Str::random(4)));
    }

    $answer = staffingSearchJson($admin, $operator, 'q=pick&scope=event', [
        ConsoleSelection::SESSION_BRAND => $a->getKey(),
        ConsoleSelection::SESSION_EVENT => $second->event_id,
    ]);

    expect(staffingSearchTitles($answer, 'staffing-team'))->toBe(['Pick team Second LAN'])
        ->and(staffingSearchTitles($answer, 'staffing-shift'))->toBe(['Pick shift Second LAN'])
        ->and(staffingSearchTitles($answer, 'staffing-crew'))->toBe(['Pick Person Second LAN']);
});

it('treats % and _ in the term as themselves', function (): void {
    [$a, , $operator, $admin] = staffingSearchWorld();
    $event = staffingSearchEvent($a, 'Summer LAN');
    $team = staffingSearchTeam($a, $event, '100% team');
    staffingSearchTeam($a, $event, '100 team');
    app(BrandContext::class)->set($a);
    Shift::factory()->forTeam($team)->create(['title' => 'Snake_shift']);
    Shift::factory()->forTeam($team)->create(['title' => 'Snakexshift']);
    staffingSearchCrew($a, $event, 'Snake_person', 'snakeone');
    staffingSearchCrew($a, $event, 'Snakexperson', 'snaketwo');

    expect(staffingSearchTitles(staffingSearchJson($admin, $operator, 'q='.urlencode('0%')), 'staffing-team'))->toBe(['100% team'])
        ->and(staffingSearchTitles(staffingSearchJson($admin, $operator, 'q='.urlencode('e_s')), 'staffing-shift'))->toBe(['Snake_shift'])
        ->and(staffingSearchTitles(staffingSearchJson($admin, $operator, 'q='.urlencode('e_p')), 'staffing-crew'))->toBe(['Snake_person']);
});

it('links to event pages the person can open', function (): void {
    [$a, , $operator, $admin] = staffingSearchWorld();
    $event = staffingSearchEvent($a, 'Summer LAN');
    $team = staffingSearchTeam($a, $event, 'Open team');
    app(BrandContext::class)->set($a);
    Shift::factory()->forTeam($team)->create(['title' => 'Open shift']);
    staffingSearchCrew($a, $event, 'Open Person', 'openp');

    $answer = staffingSearchJson($admin, $operator, 'q=open');

    foreach (['staffing-team', 'staffing-shift', 'staffing-crew'] as $type) {
        $this->actingAs($admin)->get("http://{$operator->admin_host}".staffingSearchRows($answer, $type)[0]['url'])->assertOk();
    }
});

it('answers with the same number of queries for one hit and for many', function (): void {
    [$a, , $operator, $admin] = staffingSearchWorld();
    $event = staffingSearchEvent($a, 'Summer LAN');
    $make = function (int $n) use ($a, $event): void {
        $team = staffingSearchTeam($a, $event, "Budget team {$n}", "area {$n}");
        app(BrandContext::class)->set($a);
        Shift::factory()->forTeam($team)->create(['title' => "Budget shift {$n}"]);
        staffingSearchCrew($a, $event, "Budget Person {$n}", "budget{$n}", $team, "Role {$n}");
    };
    $make(0);

    $count = function () use ($admin, $operator): int {
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        staffingSearchJson($admin, $operator, 'q=budget');

        return $queries;
    };

    $count();
    $few = $count();

    foreach (range(1, 5) as $n) {
        $make($n);
    }

    $answer = staffingSearchJson($admin, $operator, 'q=budget');

    expect(staffingSearchRows($answer, 'staffing-team'))->toHaveCount(6)
        ->and(staffingSearchRows($answer, 'staffing-shift'))->toHaveCount(6)
        ->and(staffingSearchRows($answer, 'staffing-crew'))->toHaveCount(6)
        ->and($count())->toBe($few);
});
