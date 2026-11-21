<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia;
use Konventix\Competition\Actions\FileServerResult;
use Konventix\Competition\Actions\RecordMatchResult;
use Konventix\Competition\Actions\ReportMatchResult;
use Konventix\Competition\Actions\ScheduleMatch;
use Konventix\Competition\Data\MatchReportData;
use Konventix\Competition\Desk\TournamentDesk;
use Konventix\Competition\Enums\GameServerResultMode;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Enums\ReportSource;
use Konventix\Competition\Events\MatchFinished;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\MatchHistoryEntry;
use Konventix\Competition\Models\MatchResultReport;
use Konventix\Competition\Models\MatchSlot;
use Konventix\Competition\Models\Stage;

/**
 * Spec A8 (D-CHT-13): one feature test per mode, the discipline default
 * against the competition override, and today's guards in every mode (sides
 * must match, the draw guard, a terminal match is a note).
 */
beforeEach(function (): void {
    $this->travelTo('2026-11-21 19:40:00');
    $this->brand = $this->withBrand();
});

it('automatic: records the result directly, once (0.20.0 behaviour)', function (): void {
    Event::fake([MatchFinished::class]);
    ['match' => $match, 'sides' => $sides] = serverResultMatch($this->brand);
    [$a, $b] = array_values($sides);

    event(serverResultReported($match, [$a => 2, $b => 1], $a));
    event(serverResultReported($match, [$a => 2, $b => 1], $a));

    expect($match->refresh()->state)->toBe(MatchState::Finished)
        ->and($match->winner_entrant_id)->toBe($a)
        ->and(serverResultPending($match))->toBeNull();
    Event::assertDispatchedTimes(MatchFinished::class, 1);
});

// #814 (SX31): the automatic path finished the match but never advanced the
// bracket, so the winner of every game-server result waited in round one.
it('automatic: sends the winner on into the next round, like every other settle path (#814)', function (): void {
    ['match' => $match, 'sides' => $sides] = serverResultMatch($this->brand);
    [$a, $b] = array_values($sides);

    event(serverResultReported($match, [$a => 2, $b => 1], $a));

    $stage = Stage::withoutBrandScope()->whereKey($match->stage_id)->firstOrFail();
    $next = competitionMatchAt($stage, 2, 1);

    expect($match->refresh()->state)->toBe(MatchState::Finished)
        ->and(MatchSlot::withoutBrandScope()->where('competition_match_id', $next->id)->pluck('entrant_id')->all())
        ->toContain($a)
        ->not->toContain($b);
});

it('automatic: a tied score with a named winner waits for the desk instead of settling silently (#429)', function (): void {
    ['match' => $match, 'sides' => $sides] = serverResultMatch($this->brand);
    [$a, $b] = array_values($sides);

    event(serverResultReported($match, [$a => 1, $b => 1], $b));

    expect($match->refresh()->state)->not->toBe(MatchState::Finished)
        ->and(serverResultPending($match)?->winner_entrant_id)->toBe($b)
        ->and(serverResultPending($match)?->escalated_at)->not->toBeNull();
});

it('sides_confirm: files a game-server report both sides see, records nothing', function (): void {
    ['match' => $match, 'sides' => $sides] = serverResultMatch($this->brand, disciplineMode: 'sides_confirm');
    [$a, $b] = array_values($sides);

    event(serverResultReported($match, [$a => 2, $b => 1], $a));
    event(serverResultReported($match, [$a => 2, $b => 1], $a));

    $report = serverResultPending($match);

    expect($match->refresh()->state)->toBe(MatchState::Scheduled)
        ->and($report)->not->toBeNull()
        ->and($report->source)->toBe(ReportSource::GameServer)
        ->and($report->entrant_id)->toBeNull()
        ->and($report->reported_by_user_id)->toBeNull()
        ->and($report->normalisedScores())->toBe([1 => 2, 2 => 1])
        ->and($report->escalated_at)->toBeNull()
        ->and(MatchResultReport::withoutBrandScope()->where('competition_match_id', $match->id)->count())->toBe(1)
        ->and(serverResultHistory($match))->toBe(['server_result_pending']);
});

it('desk_confirm: files the report straight into the desk\'s queue', function (): void {
    ['match' => $match, 'sides' => $sides] = serverResultMatch($this->brand, disciplineMode: 'desk_confirm');
    [$a, $b] = array_values($sides);

    event(serverResultReported($match, [$a => 2, $b => 1], $a));

    expect(serverResultPending($match)?->escalated_at?->toIso8601String())->toBe(now()->toIso8601String())
        ->and($match->refresh()->state)->toBe(MatchState::Scheduled)
        ->and(serverResultHistory($match))->toBe(['server_result_pending']);
});

it('off: only notes the result in the timeline, once', function (): void {
    ['match' => $match, 'sides' => $sides] = serverResultMatch($this->brand, disciplineMode: 'off');
    [$a, $b] = array_values($sides);

    event(serverResultReported($match, [$a => 2, $b => 1], $a));
    event(serverResultReported($match, [$a => 2, $b => 1], $a));

    $entry = MatchHistoryEntry::withoutBrandScope()->where('competition_match_id', $match->id)->sole();

    expect($match->refresh()->state)->toBe(MatchState::Scheduled)
        ->and(serverResultPending($match))->toBeNull()
        ->and(serverResultHistory($match))->toBe(['session_result'])
        ->and($entry->payloadData()->scores)->toBe([1 => 2, 2 => 1]);
});

it('off: notes the same result again after the match was rescheduled and replayed (#429)', function (): void {
    ['match' => $match, 'sides' => $sides] = serverResultMatch($this->brand, disciplineMode: 'off');
    [$a, $b] = array_values($sides);

    event(serverResultReported($match, [$a => 2, $b => 1], $a));
    app(ScheduleMatch::class)->handle($match->fresh(), now()->addHour());
    event(serverResultReported($match, [$a => 2, $b => 1], $a));
    event(serverResultReported($match, [$a => 2, $b => 1], $a));

    expect(serverResultHistory($match))->toBe(['session_result', 'rescheduled', 'session_result']);
});

it('follows the competition\'s override over the discipline\'s default', function (): void {
    ['match' => $match, 'sides' => $sides, 'competition' => $competition] = serverResultMatch($this->brand, ['game_server_results' => 'off'], disciplineMode: 'sides_confirm');
    [$a, $b] = array_values($sides);

    event(serverResultReported($match, [$a => 2, $b => 1], $a));

    expect(serverResultHistory($match))->toBe(['session_result'])
        ->and(serverResultPending($match))->toBeNull();

    Competition::withoutBrandScope()->whereKey($competition->id)->update(['game_server_results' => null]);
    event(serverResultReported($match, [$a => 3, $b => 1], $a, '2026-11-21T19:50:00+00:00'));

    expect(serverResultPending($match))->not->toBeNull();
});

it('sends sides_confirm to the desk where only the desk may submit', function (): void {
    ['match' => $match, 'sides' => $sides] = serverResultMatch($this->brand, ['result_submission_mode' => 'desk_only'], disciplineMode: 'sides_confirm');
    [$a, $b] = array_values($sides);

    event(serverResultReported($match, [$a => 2, $b => 1], $a));

    expect(serverResultPending($match)?->escalated_at)->not->toBeNull();
});

it('keeps today\'s guards in every mode', function (string $mode): void {
    ['match' => $match, 'sides' => $sides] = serverResultMatch($this->brand, disciplineMode: $mode);
    [$a, $b] = array_values($sides);

    // A draw an elimination bracket cannot carry, and sides that are not the match's.
    event(serverResultReported($match, [$a => 1, $b => 1], null));
    event(serverResultReported($match, [$a => 2, '01JSTRANGER000000000000000' => 0], $a));

    expect(serverResultPending($match))->toBeNull()
        ->and($match->refresh()->state)->toBe(MatchState::Scheduled)
        ->and(serverResultHistory($match))->toBe(['session_failed', 'session_failed']);

    // A terminal match: a note, never a report.
    $match->forceFill(['state' => MatchState::Cancelled])->save();
    event(serverResultReported($match, [$a => 2, $b => 0], $a));

    expect(serverResultPending($match))->toBeNull()
        ->and(serverResultHistory($match))->toBe(['session_failed', 'session_failed', 'session_failed']);
})->with(['sides_confirm', 'desk_confirm', 'off']);

it('leaves a pending server report out of the desk\'s dispute list', function (): void {
    ['match' => $match, 'sides' => $sides, 'competition' => $competition, 'members' => $members] = serverResultMatch($this->brand, disciplineMode: 'sides_confirm');
    [$a, $b] = array_values($sides);
    event(serverResultReported($match, [$a => 2, $b => 1], $a));
    $match->forceFill(['disputed_at' => now()])->save();

    $desk = app(TournamentDesk::class)->for($competition);

    expect($desk->disputes[0]->reports)->toBe([]);
});

it('renders the desk for a disputed match with a pending server report and lists the sides\' claims only', function (): void {
    ['match' => $match, 'sides' => $sides, 'competition' => $competition, 'members' => $members] = serverResultMatch($this->brand, disciplineMode: 'sides_confirm');
    [$a, $b] = array_values($sides);

    // The sides disagree (a dispute), and a game-server report is pending beside their claims.
    app(ReportMatchResult::class)->handle($match, Entrant::query()->findOrFail($a), new MatchReportData(scores: [1 => 2, 2 => 1]), $members[$a]);
    app(ReportMatchResult::class)->handle($match->refresh(), Entrant::query()->findOrFail($b), new MatchReportData(scores: [1 => 1, 2 => 2]), $members[$b]);
    app(FileServerResult::class)->handle($match->refresh(), [1 => 2, 2 => 0], $a, false);

    expect(serverResultPending($match))->not->toBeNull();

    [, $admin] = competitionOperator([
        'platform.access-admin',
        'competition.view-competitions',
        'competition.record-results',
    ]);

    $this->actingAs($admin)
        ->get('http://admin.tournaments.test/admin/competitions/'.$competition->getKey().'/desk')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('desk.disputes', 1)
            ->has('desk.disputes.0.reports', 2)
            ->where('desk.disputes.0.reports.0.entrantId', $a)
            ->where('desk.disputes.0.reports.1.entrantId', $b));
});

it('reads the discipline\'s default from an already loaded relation', function (): void {
    ['competition' => $competition] = serverResultMatch($this->brand, disciplineMode: 'desk_confirm');
    $competition->load('discipline');

    DB::flushQueryLog();
    DB::enableQueryLog();
    $mode = $competition->gameServerResultMode();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($mode)->toBe(GameServerResultMode::DeskConfirm)
        ->and($queries)->toBe([]);
});

it('defaults a report built in memory to a side\'s claim', function (): void {
    expect((new MatchResultReport)->source)->toBe(ReportSource::Participant);
});

it('removes a pending server report when the match is recorded another way, and keeps it on the timeline', function (): void {
    ['match' => $match, 'sides' => $sides] = serverResultMatch($this->brand, disciplineMode: 'desk_confirm');
    [$a, $b] = array_values($sides);

    event(serverResultReported($match, [$a => 2, $b => 1], $a));
    expect(serverResultPending($match))->not->toBeNull();

    app(RecordMatchResult::class)->handle($match->refresh(), [$a => 1, $b => 2], $b);

    expect(serverResultPending($match))->toBeNull()
        ->and($match->refresh()->winner_entrant_id)->toBe($b)
        ->and(serverResultHistory($match))->toBe(['server_result_pending', 'recorded']);
});
