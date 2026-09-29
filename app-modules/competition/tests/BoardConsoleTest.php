<?php

declare(strict_types=1);

use Inertia\Testing\AssertableInertia;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Navigation\NavigationRegistry;

function boardConsoleUrl(string $path): string
{
    return 'http://admin.tournaments.test/admin'.$path;
}

/** A brand, its event known to the console, and a drawn competition on it. */
function boardConsoleEvent(): array
{
    $brand = Brand::factory()->create();
    app(BrandContext::class)->set($brand);
    $eventId = competitionPublicEvent($brand->getKey());
    competitionConsoleEvent($brand, 'SXLan 27', $eventId);
    [$competition] = competitionFieldWithRosters(4, ['status' => CompetitionStatus::Running, 'event_id' => $eventId, 'starts_at' => '2026-11-20 18:00:00']);
    $stage = competitionGeneratedStage($competition);

    return [$brand, $eventId, $competition, $stage];
}

it('renders the board for the chosen event with ViewCompetitions', function (): void {
    [, $eventId, $competition] = boardConsoleEvent();
    [, $admin] = competitionOperator(['platform.access-admin', 'competition.view-competitions']);

    $this->actingAs($admin)
        ->get(boardConsoleUrl("/competitions/board?event={$eventId}"))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/competitions/board/Board')
            ->where('page.selectedEventId', $eventId)
            ->where('page.board.rows.0.competitionId', $competition->id)
            ->where('page.powers.manageSchedule', false)
            ->has('page.events', 1));
});

it('answers the JSON endpoint with the same board, and 403 without the capability', function (): void {
    [, $eventId, $competition] = boardConsoleEvent();
    [, $admin] = competitionOperator(['platform.access-admin', 'competition.view-competitions']);
    [, $nobody] = competitionOperator(['platform.access-admin']);

    $this->actingAs($admin)
        ->getJson(boardConsoleUrl("/competitions/board/data?event={$eventId}&box=15"))
        ->assertOk()
        ->assertJsonPath('eventId', $eventId)
        ->assertJsonPath('boxMinutes', 15)
        ->assertJsonPath('rows.0.competitionId', $competition->id);

    $this->actingAs($nobody)->getJson(boardConsoleUrl("/competitions/board/data?event={$eventId}"))->assertForbidden();
});

it('404s another operator\'s event and stage', function (): void {
    [, $eventId, , $stage] = boardConsoleEvent();
    $other = Operator::factory()->create(['admin_host' => 'admin.elsewhere.test']);
    [, $stranger] = competitionOperator(['platform.access-admin', 'competition.view-competitions'], $other, 'admin.elsewhere.test');

    $this->actingAs($stranger)->getJson("http://admin.elsewhere.test/admin/competitions/board/data?event={$eventId}")->assertNotFound();
    $this->actingAs($stranger)->get("http://admin.elsewhere.test/admin/competitions/board?event={$eventId}")->assertNotFound();
    $this->actingAs($stranger)->getJson("http://admin.elsewhere.test/admin/competition-stages/{$stage->id}/board")->assertNotFound();
});

it('404s every board endpoint for a brand with competition switched off', function (): void {
    [, $eventId, , $stage] = boardConsoleEvent();
    [, $admin] = competitionOperator(['platform.access-admin', 'competition.view-competitions'], activateCompetition: false);

    $this->actingAs($admin)->getJson(boardConsoleUrl("/competitions/board/data?event={$eventId}"))->assertNotFound();
    $this->actingAs($admin)->get(boardConsoleUrl("/competitions/board?event={$eventId}"))->assertNotFound();
    $this->actingAs($admin)->getJson(boardConsoleUrl("/competition-stages/{$stage->id}/board"))->assertNotFound();
});

it('opens a block: the desk of that stage and its people', function (): void {
    [, , , $stage] = boardConsoleEvent();
    [, $admin] = competitionOperator(['platform.access-admin', 'competition.view-competitions']);

    $this->actingAs($admin)
        ->getJson(boardConsoleUrl("/competition-stages/{$stage->id}/board"))
        ->assertOk()
        ->assertJsonPath('desk.stage.id', $stage->id)
        ->assertJsonCount(4, 'people');
});

it('lists the board in the console navigation after Competitions', function (): void {
    $items = app(NavigationRegistry::class)->all()->filter(fn ($item): bool => $item->module === 'competition');

    expect($items->firstWhere('url', '/admin/competitions/board')?->label)->toBe('Competition board');
});
