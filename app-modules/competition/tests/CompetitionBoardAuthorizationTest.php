<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Konventix\Competition\Actions\CallToPlay;
use Konventix\Competition\Actions\CorrectMatchResult;
use Konventix\Competition\Actions\CreatePause;
use Konventix\Competition\Actions\DeletePause;
use Konventix\Competition\Actions\GenerateBracket;
use Konventix\Competition\Actions\RecordResultAtDesk;
use Konventix\Competition\Actions\UndoCheckIn;
use Konventix\Competition\Actions\UpdateCompetition;
use Konventix\Competition\Actions\UpdatePause;
use Konventix\Competition\Actions\UpdateStagePlan;
use Konventix\Competition\Data\PauseData;
use Konventix\Competition\Data\StagePlanData;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionPause;
use Konventix\Competition\Queries\DeskInboxCompetitionsQuery;
use Konventix\Competition\Queries\PausesAdminQuery;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;

/**
 * ADR-0015 step 4 for the board, its pauses and calls, and the chat inbox
 * (addendum §5.1, R25, R26, R28): one denial per Action, the board writes
 * through the dispatcher for the desk, the row rule on a sibling brand, the
 * two Queries, and the desk powers read from the Actions' capabilities. The
 * pages and channels stay pinned by the board, desk and channel suites.
 */
function compBoardAuthPause(string $label = 'Quiz'): PauseData
{
    return PauseData::validateAndCreate(['label' => $label, 'startsAt' => '2026-11-20T19:00:00+00:00', 'endsAt' => '2026-11-20T20:00:00+00:00', 'kind' => 'stop']);
}

function compBoardAuthPlan(): StagePlanData
{
    return StagePlanData::validateAndCreate(['turnaroundMinutes' => 45, 'reserveMinutes' => 10, 'calibrate' => true, 'roundOverrides' => []]);
}

it('refuses each board Action to a person without its capability, audited and logged, and writes nothing', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $eventId = competitionPublicEvent((string) $brand->getKey());
    [$competition] = competitionFieldWithRosters(4, ['event_id' => $eventId, 'status' => CompetitionStatus::Running]);
    $stage = competitionGeneratedStage($competition);
    $pause = CompetitionPause::factory()->create(['event_id' => $eventId]);

    foreach ([
        [UpdateStagePlan::class, [$stage, compBoardAuthPlan()]],
        [CallToPlay::class, [$stage, null, null]],
        [CreatePause::class, [(string) $brand->getKey(), $eventId, compBoardAuthPause('Denied')]],
        [UpdatePause::class, [$pause, compBoardAuthPause('Renamed')]],
        [DeletePause::class, [$pause]],
    ] as [$action, $arguments]) {
        competitionAssertDenied($action, ...$arguments);
    }

    expect(CompetitionPause::query()->where('label', 'Denied')->exists())->toBeFalse()
        ->and($pause->refresh()->label)->toBe('Night');
});

it('runs the board writes through the dispatcher for the desk and holds a brand user to their brand', function (): void {
    [$operator, $desk] = competitionOperator(['platform.access-admin', 'competition.view-competitions', 'competition.manage-schedule']);
    $a = Brand::factory()->for($operator)->create();
    $b = Brand::factory()->for($operator)->create();
    $this->activateModule('competition', $a);
    $this->activateModule('competition', $b);
    $this->withBrand($a);
    $eventId = competitionPublicEvent((string) $a->getKey());
    [$competition] = competitionFieldWithRosters(4, ['event_id' => $eventId, 'status' => CompetitionStatus::Running]);
    $stage = competitionGeneratedStage($competition);
    $this->withBrand($b);
    $theirs = CompetitionPause::factory()->create();
    app(BrandContext::class)->forget();
    competitionConsoleSignIn($operator, $desk);
    $dispatcher = app(ActionDispatcher::class);

    $pause = $dispatcher->dispatch(CreatePause::class, (string) $a->getKey(), $eventId, compBoardAuthPause());
    expect($dispatcher->dispatch(UpdatePause::class, $pause, compBoardAuthPause('Pizza'))->label)->toBe('Pizza');
    $dispatcher->dispatch(DeletePause::class, $pause->refresh());
    expect(CompetitionPause::withoutBrandScope()->whereKey($pause->id)->exists())->toBeFalse();

    expect($dispatcher->dispatch(UpdateStagePlan::class, $stage, compBoardAuthPlan())->turnaround_minutes)->toBe(45)
        ->and($dispatcher->dispatch(CallToPlay::class, $stage, null, (string) $desk->getKey()))->toBeInt();

    $user = brandConsoleUser($a, ['platform.access-admin', 'competition.view-competitions', 'competition.manage-schedule']);
    competitionConsoleSignIn($operator, $user, (string) $a->getKey());
    expect(fn () => app(ActionDispatcher::class)->dispatch(DeletePause::class, $theirs))->toThrow(ModelNotFoundException::class)
        ->and(fn () => app(ActionDispatcher::class)->dispatch(CreatePause::class, (string) $b->getKey(), $theirs->event_id, compBoardAuthPause('Fremd')))->toThrow(AuthorizationDenied::class);
});

it('refuses the pause Query without the view capability and narrows it to the console scope', function (): void {
    $this->actingAs(User::factory()->create());
    expect(fn () => app(ActionDispatcher::class)->query(PausesAdminQuery::class, []))->toThrow(AuthorizationDenied::class);

    [$operator] = competitionOperator();
    $a = Brand::factory()->for($operator)->create();
    $b = Brand::factory()->for($operator)->create();
    $this->withBrand($a);
    $mine = CompetitionPause::factory()->create();
    $this->withBrand($b);
    CompetitionPause::factory()->create();
    app(BrandContext::class)->forget();
    $user = brandConsoleUser($a, ['platform.access-admin', 'competition.view-competitions']);
    competitionConsoleSignIn($operator, $user, (string) $a->getKey());

    expect(app(ActionDispatcher::class)->query(PausesAdminQuery::class, [(string) $a->getKey(), (string) $b->getKey()])->pluck('id')->all())->toBe([$mine->id]);
});

it('lets a community moderator and the desk find a competition for the chat inbox, and nobody else', function (): void {
    [$operator, $moderator] = competitionOperator(['platform.access-admin', 'community.moderate-community']);
    [, $desk] = competitionOperator(['platform.access-admin', 'competition.record-results'], $operator);
    [, $viewer] = competitionOperator(['platform.access-admin', 'competition.view-competitions'], $operator);
    $brand = $this->withBrand(Brand::factory()->for($operator)->create());
    $competition = Competition::factory()->create();
    app(BrandContext::class)->forget();
    $brandIds = [(string) $brand->getKey()];

    foreach ([[$moderator, 1], [$desk, 1], [$viewer, 0]] as [$user, $expected]) {
        competitionConsoleSignIn($operator, $user);
        expect(app(ActionDispatcher::class)->query(DeskInboxCompetitionsQuery::class, $brandIds)->whereKey($competition->id)->count())->toBe($expected);
    }
});

it('reads every desk power from the capability of the Action behind it', function (): void {
    expect(UndoCheckIn::capability())->toBe(Permission::CheckInEntrants)
        ->and(RecordResultAtDesk::capability())->toBe(Permission::RecordResults)
        ->and(CorrectMatchResult::capability())->toBe(Permission::CorrectResults)
        ->and(GenerateBracket::capability())->toBe(Permission::ManageSchedule)
        ->and(UpdateCompetition::capability())->toBe(Permission::ManageCompetitions);
});
