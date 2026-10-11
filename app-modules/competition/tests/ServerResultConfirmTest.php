<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia;
use Konventix\Competition\Actions\ConfirmMatchResult;
use Konventix\Competition\Actions\ConfirmServerResult;
use Konventix\Competition\Actions\ConfirmServerResultAtDesk;
use Konventix\Competition\Actions\DisputeMatchResult;
use Konventix\Competition\Actions\RejectServerResult;
use Konventix\Competition\Actions\ReportMatchResult;
use Konventix\Competition\Actions\ResolveDispute;
use Konventix\Competition\Data\MatchReportData;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Events\MatchFinished;
use Konventix\Competition\Exceptions\ResultSubmissionException;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\MatchHistoryEntry;
use Konventix\Competition\Models\MatchResultReport;
use Konventix\Competition\Models\MatchSlot;
use Konventix\Identity\Models\User;

/**
 * Spec A8, `sides_confirm`: the server's result is recorded when both
 * sides confirm; either side may dispute (the desk resolves) or report its
 * own result, which replaces the server's and the history keeps both; after
 * the competition's confirm window the report goes to the desk and nothing
 * records on its own. Review Focus 4: whatever races whom, exactly one
 * result is recorded and the timeline shows everything that happened.
 */
beforeEach(function (): void {
    $this->travelTo('2026-11-21 19:40:00');
    $this->brand = $this->withBrand();
    ['match' => $this->match, 'sides' => $sides, 'members' => $this->members, 'competition' => $this->competition]
        = serverResultMatch($this->brand, ['slug' => 'main-cup'], disciplineMode: 'sides_confirm');
    [$this->a, $this->b] = array_values($sides);
    event(serverResultReported($this->match, [$this->a => 2, $this->b => 1], $this->a));
    $this->match->refresh();
});

function serverConfirmEntrant(string $id): Entrant
{
    return Entrant::withoutBrandScope()->findOrFail($id);
}

function serverConfirmBy(object $test, string $entrantId): void
{
    app(ConfirmServerResult::class)->handle($test->match->fresh(), serverConfirmEntrant($entrantId), $test->members[$entrantId]);
}

it('records the server result only once both sides confirmed', function (): void {
    Event::fake([MatchFinished::class]);

    serverConfirmBy($this, $this->a);
    serverConfirmBy($this, $this->a);

    expect($this->match->fresh()->state)->toBe(MatchState::Scheduled)
        ->and(serverResultPending($this->match)?->confirmedPositions())->toBe([1]);

    serverConfirmBy($this, $this->b);

    $match = $this->match->fresh();
    expect($match->state)->toBe(MatchState::Finished)
        ->and($match->winner_entrant_id)->toBe($this->a)
        ->and(serverResultPending($match))->toBeNull()
        ->and(serverResultHistory($match))->toBe(['server_result_pending', 'server_result_confirmed', 'server_result_confirmed', 'recorded']);
    Event::assertDispatchedTimes(MatchFinished::class, 1);
});

it('records a tied knockout map the server decided once both sides confirmed, for the winner it named (#429)', function (): void {
    app(RejectServerResult::class)->handle($this->match->fresh(), '01JDESK0000000000000000000', (string) serverResultPending($this->match)?->id);
    event(serverResultReported($this->match, [$this->a => 1, $this->b => 1], $this->b));

    expect(serverResultPending($this->match)?->winner_entrant_id)->toBe($this->b);

    serverConfirmBy($this, $this->a);
    expect($this->match->fresh()->state)->toBe(MatchState::Scheduled);
    serverConfirmBy($this, $this->b);

    expect($this->match->fresh()->state)->toBe(MatchState::Finished)
        ->and($this->match->fresh()->winner_entrant_id)->toBe($this->b);
});

it('shows the sides the team the server named for a tied score before they confirm (S3b review)', function (): void {
    app(RejectServerResult::class)->handle($this->match->fresh(), '01JDESK0000000000000000000', (string) serverResultPending($this->match)?->id);
    event(serverResultReported($this->match, [$this->a => 1, $this->b => 1], $this->b));

    competitionPublicEvent((string) $this->brand->getKey(), $this->competition->event_id);
    $player = User::factory()->create(['id' => $this->members[$this->a]]);
    $teamName = CompetitionTeam::query()->whereKey(Entrant::query()->whereKey($this->b)->value('competition_team_id'))->value('name');

    $this->actingAs($player)->get('/events/event-'.strtolower($this->competition->event_id).'/tournaments/main-cup/matches/'.$this->match->id)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('page.viewer.serverReportWinnerName', $teamName)
            ->where('page.viewer.canConfirmServer', true));
});

it('records exactly once when the second confirmation and the desk race, whichever holds the lock first (#429)', function (): void {
    Event::fake([MatchFinished::class]);

    // A test cannot run two requests at once (every test shares one wrapping
    // transaction), but it can do what the lock makes of a race: both
    // requests loaded the match while it was still open, and the one that
    // gets the lock second works on a stale model.
    $stale = $this->match->fresh();
    $second = $this->match->fresh();
    serverConfirmBy($this, $this->a);

    app(ConfirmServerResult::class)->handle($stale, serverConfirmEntrant($this->b), $this->members[$this->b]);

    expect($this->match->fresh()->state)->toBe(MatchState::Finished)
        ->and(fn () => app(ConfirmServerResult::class)->handle($second, serverConfirmEntrant($this->b), $this->members[$this->b]))->toThrow(Exception::class)
        ->and(serverResultHistory($this->match))->toBe(['server_result_pending', 'server_result_confirmed', 'server_result_confirmed', 'recorded']);
    Event::assertDispatchedTimes(MatchFinished::class, 1);
});

it('lets nobody but a side\'s roster confirm', function (): void {
    expect(fn () => app(ConfirmServerResult::class)->handle($this->match->fresh(), serverConfirmEntrant($this->a), '01JSTRANGER000000000000000'))
        ->toThrow(ResultSubmissionException::class);

    expect(serverResultPending($this->match)?->confirmedPositions())->toBe([]);
});

it('opens the dispute flow from a server report; the desk resolves it and the report goes', function (): void {
    app(DisputeMatchResult::class)->handle($this->match->fresh(), serverConfirmEntrant($this->b), 'We won the second map.', $this->members[$this->b]);

    expect($this->match->fresh()->isDisputed())->toBeTrue()
        ->and(serverResultPending($this->match))->not->toBeNull()
        ->and(fn () => serverConfirmBy($this, $this->a))->toThrow(ResultSubmissionException::class);

    app(ResolveDispute::class)->handle($this->match->fresh(), [1 => 1, 2 => 2], $this->b, '01JDESK0000000000000000000', 'Replay showed Bravo won.');

    expect($this->match->fresh()->winner_entrant_id)->toBe($this->b)
        ->and(serverResultPending($this->match))->toBeNull()
        ->and(serverResultHistory($this->match))->toContain('server_result_pending', 'disputed', 'resolved', 'recorded');
});

it('lets a participant report replace the pending server report, the history keeping both', function (): void {
    app(ReportMatchResult::class)->handle($this->match->fresh(), serverConfirmEntrant($this->b), new MatchReportData(scores: [1 => 1, 2 => 2]), $this->members[$this->b]);

    expect(serverResultPending($this->match))->toBeNull()
        ->and($this->match->fresh()->state)->toBe(MatchState::Scheduled)
        ->and(serverResultHistory($this->match))->toBe(['server_result_pending', 'reported']);
});

it('records exactly one result when one side confirms the server while the other reports a different score (Review Focus 4)', function (): void {
    Event::fake([MatchFinished::class]);

    serverConfirmBy($this, $this->a);
    app(ReportMatchResult::class)->handle($this->match->fresh(), serverConfirmEntrant($this->b), new MatchReportData(scores: [1 => 0, 2 => 2]), $this->members[$this->b]);

    expect(fn () => serverConfirmBy($this, $this->a))->toThrow(ResultSubmissionException::class)
        ->and($this->match->fresh()->state)->toBe(MatchState::Scheduled);

    app(ConfirmMatchResult::class)->handle($this->match->fresh(), serverConfirmEntrant($this->a), $this->members[$this->a]);

    $match = $this->match->fresh();
    expect($match->winner_entrant_id)->toBe($this->b)
        ->and(serverResultHistory($match))->toBe(['server_result_pending', 'server_result_confirmed', 'reported', 'confirmed', 'recorded']);
    Event::assertDispatchedTimes(MatchFinished::class, 1);
});

it('hands the report to the desk after the confirm window, once, and records nothing on its own', function (): void {
    $this->travel(9)->minutes();
    $this->artisan('competition:signup-tick')->assertSuccessful();

    expect(serverResultPending($this->match)?->escalated_at)->toBeNull();

    $this->travel(2)->minutes();
    $this->artisan('competition:signup-tick')->assertSuccessful();
    $this->artisan('competition:signup-tick')->assertSuccessful();

    expect(serverResultPending($this->match)?->escalated_at)->not->toBeNull()
        ->and($this->match->fresh()->state)->toBe(MatchState::Scheduled)
        ->and(serverResultHistory($this->match))->toBe(['server_result_pending', 'server_result_escalated']);
});

it('honours the competition\'s own confirm window', function (): void {
    Competition::withoutBrandScope()->whereKey($this->competition->id)->update(['game_server_confirm_minutes' => 3]);

    $this->travel(4)->minutes();
    $this->artisan('competition:signup-tick')->assertSuccessful();

    expect(serverResultPending($this->match)?->escalated_at)->not->toBeNull();
});

/** A second match of the same stage with its own pending server report, filed a minute after the first one's. */
function serverConfirmSecondReport(object $test): CompetitionMatch
{
    $second = CompetitionMatch::withoutBrandScope()
        ->where('stage_id', $test->match->stage_id)
        ->where('round', 1)
        ->where('position', 2)
        ->firstOrFail();
    $second->forceFill(['state' => MatchState::Scheduled, 'scheduled_at' => now()->addMinutes(10)])->save();

    $test->travel(1)->minutes();
    [$x, $y] = array_values(competitionSidesOf($second));
    event(serverResultReported($second, [$x => 2, $y => 0], $x));

    return $second->refresh();
}

it('lets one failing report not stop the escalation pass (final review M6)', function (): void {
    Exceptions::fake();
    $second = serverConfirmSecondReport($this);
    $this->travel(11)->minutes();

    // The older report (the first match) cannot be escalated.
    Event::listen('eloquent.creating: '.MatchHistoryEntry::class, function (MatchHistoryEntry $entry): void {
        if ($entry->competition_match_id === $this->match->id) {
            throw new RuntimeException('transient failure');
        }
    });

    $this->artisan('competition:signup-tick')->assertSuccessful();

    expect(serverResultPending($this->match)?->escalated_at)->toBeNull()
        ->and(serverResultPending($second)?->escalated_at)->not->toBeNull();
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'transient failure');
});

it('logs the ids when it drops a report whose match is no longer open (final review M6)', function (): void {
    Log::spy();
    CompetitionMatch::withoutBrandScope()->whereKey($this->match->id)->update(['state' => MatchState::Cancelled->value]);
    $this->travel(11)->minutes();

    $this->artisan('competition:signup-tick')->assertSuccessful();

    expect(serverResultPending($this->match))->toBeNull();
    Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context = []): bool => ($context['match_id'] ?? null) === $this->match->id
        && isset($context['report_id'], $context['competition_id']))->once();
});

it('hands the report to the desk when the escalation fires in the middle of the confirmations, and the desk records it once (Review Focus 4)', function (): void {
    Event::fake([MatchFinished::class]);

    serverConfirmBy($this, $this->a);
    $this->travel(11)->minutes();
    $this->artisan('competition:signup-tick')->assertSuccessful();

    // Ruling (fix round 1, M1): once escalated, the desk owns the result.
    expect(fn () => serverConfirmBy($this, $this->b))->toThrow(ResultSubmissionException::class)
        ->and($this->match->fresh()->state)->toBe(MatchState::Scheduled)
        ->and(serverResultPending($this->match)?->confirmedPositions())->toBe([1]);

    app(ConfirmServerResultAtDesk::class)->handle($this->match->fresh(), '01JDESK0000000000000000000', serverResultPending($this->match)->id);
    $this->artisan('competition:signup-tick')->assertSuccessful();

    expect($this->match->fresh()->state)->toBe(MatchState::Finished)
        ->and(serverResultHistory($this->match))->toBe(['server_result_pending', 'server_result_confirmed', 'server_result_escalated', 'server_result_confirmed', 'recorded']);
    Event::assertDispatchedTimes(MatchFinished::class, 1);
});

it('still lets a side\'s own report replace an escalated server report', function (): void {
    $this->travel(11)->minutes();
    $this->artisan('competition:signup-tick')->assertSuccessful();

    app(ReportMatchResult::class)->handle($this->match->fresh(), serverConfirmEntrant($this->b), new MatchReportData(scores: [1 => 1, 2 => 2]), $this->members[$this->b]);

    expect(serverResultPending($this->match))->toBeNull()
        ->and(serverResultHistory($this->match))->toBe(['server_result_pending', 'server_result_escalated', 'reported']);
});

it('lets no side confirm where the desk confirms server results', function (string $setting): void {
    $attributes = $setting === 'desk_confirm'
        ? ['game_server_results' => 'desk_confirm']
        : ['result_submission_mode' => 'desk_only'];
    Competition::withoutBrandScope()->whereKey($this->competition->id)->update($attributes);

    expect(fn () => serverConfirmBy($this, $this->a))->toThrow(ResultSubmissionException::class)
        ->and(fn () => serverConfirmBy($this, $this->b))->toThrow(ResultSubmissionException::class)
        ->and($this->match->fresh()->state)->toBe(MatchState::Scheduled)
        ->and(serverResultPending($this->match)?->confirmedPositions())->toBe([]);
})->with(['desk_confirm competition' => 'desk_confirm', 'desk_only competition on a sides_confirm discipline' => 'desk_only']);

it('offers no confirm on the match page where the desk has the server result', function (string $setting): void {
    if ($setting === 'escalated') {
        $this->travel(11)->minutes();
        $this->artisan('competition:signup-tick')->assertSuccessful();
    } else {
        Competition::withoutBrandScope()->whereKey($this->competition->id)->update(['game_server_results' => 'desk_confirm']);
    }

    competitionPublicEvent((string) $this->brand->getKey(), $this->competition->event_id);
    $player = User::factory()->create(['id' => $this->members[$this->a]]);

    $this->actingAs($player)->get('/events/event-'.strtolower($this->competition->event_id).'/tournaments/main-cup/matches/'.$this->match->id)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('page.viewer.serverReport.1', 2)
            ->where('page.viewer.canConfirmServer', false)
            ->where('page.viewer.serverReportWithDesk', true));

    expect(fn () => serverConfirmBy($this, $this->a))->toThrow(ResultSubmissionException::class);
})->with(['escalated' => 'escalated', 'desk_confirm' => 'desk_confirm']);

it('counts a confirmation for the team that gave it, not for whoever stands in its slot later', function (): void {
    serverConfirmBy($this, $this->a);

    $newcomer = collect(array_keys($this->members))->first(fn (string $id): bool => ! in_array($id, [$this->a, $this->b], true));
    MatchSlot::withoutBrandScope()->where('competition_match_id', $this->match->id)->where('position', 1)->update(['entrant_id' => $newcomer]);

    serverConfirmBy($this, $this->b);

    $sides = competitionSidesOf($this->match);
    expect($this->match->fresh()->state)->toBe(MatchState::Scheduled)
        ->and(serverResultPending($this->match)?->confirmedPositions($sides))->toBe([2]);

    serverConfirmBy($this, $newcomer);

    expect($this->match->fresh()->state)->toBe(MatchState::Finished)
        ->and($this->match->fresh()->winner_entrant_id)->toBe($newcomer);
});

it('names the side that confirmed on the match room\'s system line, and the desk\'s confirm without one', function (): void {
    serverConfirmBy($this, $this->a);

    $entry = MatchHistoryEntry::withoutBrandScope()
        ->where('competition_match_id', $this->match->id)
        ->where('kind', 'server_result_confirmed')
        ->sole();

    expect($entry->payloadData()->entrantId)->toBe($this->a)
        ->and($entry->payloadData()->roomParams([$this->a => 1, $this->b => 2]))->toMatchArray(['side' => 1]);
});

it('shows the desk the pending server report as evidence on a dispute, the claims list keeping the sides\' reports only', function (): void {
    app(ReportMatchResult::class)->handle($this->match->fresh(), serverConfirmEntrant($this->b), new MatchReportData(scores: [1 => 1, 2 => 2]), $this->members[$this->b]);
    event(serverResultReported($this->match, [$this->a => 0, $this->b => 2], $this->b));
    app(DisputeMatchResult::class)->handle($this->match->fresh(), serverConfirmEntrant($this->a), 'The server crashed in map two.', $this->members[$this->a]);

    [, $desk] = competitionOperator(['platform.access-admin', 'competition.view-competitions', 'competition.record-results']);

    $this->actingAs($desk)
        ->get("http://admin.tournaments.test/admin/competitions/{$this->competition->id}/desk")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('desk.disputes', 1)
            ->has('desk.disputes.0.reports', 1)
            ->where('desk.disputes.0.reports.0.entrantId', $this->b)
            ->where('desk.disputes.0.serverReport.scores.1', 0)
            ->where('desk.disputes.0.serverReport.scores.2', 2)
            ->where('desk.disputes.0.serverReport.winnerEntrantId', $this->b)
            ->where('desk.disputes.0.serverReport.reportedAt', fn (string $at): bool => $at !== ''));
});

it('keeps the server report as evidence when a side disagrees: the dispute card still shows it, and nothing is pending any more (#429)', function (): void {
    app(ReportMatchResult::class)->handle($this->match->fresh(), serverConfirmEntrant($this->b), new MatchReportData(scores: [1 => 1, 2 => 2]), $this->members[$this->b]);
    app(ReportMatchResult::class)->handle($this->match->fresh(), serverConfirmEntrant($this->a), new MatchReportData(scores: [1 => 2, 2 => 0]), $this->members[$this->a]);

    expect($this->match->fresh()->isDisputed())->toBeTrue()
        ->and(serverResultPending($this->match))->toBeNull()
        ->and(MatchResultReport::withoutBrandScope()->where('competition_match_id', $this->match->id)->where('source', 'game_server')->whereNotNull('superseded_at')->count())->toBe(1);

    [, $desk] = competitionOperator(['platform.access-admin', 'competition.view-competitions', 'competition.record-results']);

    $this->actingAs($desk)
        ->get("http://admin.tournaments.test/admin/competitions/{$this->competition->id}/desk")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('desk.disputes', 1)
            ->has('desk.disputes.0.reports', 2)
            ->where('desk.disputes.0.serverReport.scores.1', 2)
            ->where('desk.disputes.0.serverReport.scores.2', 1)
            ->has('desk.serverResults', 0));
});

it('shows a dispute without a pending server report with no server evidence', function (): void {
    app(RejectServerResult::class)->handle($this->match->fresh(), '01JDESK0000000000000000000', (string) serverResultPending($this->match)?->id);
    app(ReportMatchResult::class)->handle($this->match->fresh(), serverConfirmEntrant($this->b), new MatchReportData(scores: [1 => 1, 2 => 2]), $this->members[$this->b]);
    app(DisputeMatchResult::class)->handle($this->match->fresh(), serverConfirmEntrant($this->a), 'No.', $this->members[$this->a]);

    [, $desk] = competitionOperator(['platform.access-admin', 'competition.view-competitions', 'competition.record-results']);

    $this->actingAs($desk)
        ->get("http://admin.tournaments.test/admin/competitions/{$this->competition->id}/desk")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('desk.disputes.0.serverReport', null));
});

it('records once when the mode changes to automatic while a report waits, and the pending report goes (Review Focus 4)', function (): void {
    Event::fake([MatchFinished::class]);
    Competition::withoutBrandScope()->whereKey($this->competition->id)->update(['game_server_results' => 'automatic']);

    event(serverResultReported($this->match, [$this->a => 2, $this->b => 1], $this->a));

    expect($this->match->fresh()->state)->toBe(MatchState::Finished)
        ->and(serverResultPending($this->match))->toBeNull()
        ->and(fn () => serverConfirmBy($this, $this->a))->toThrow(ResultSubmissionException::class);
    Event::assertDispatchedTimes(MatchFinished::class, 1);
});

it('shows both sides the server result on the match page and takes the confirm through the route', function (): void {
    competitionPublicEvent((string) $this->brand->getKey(), $this->competition->event_id);
    $player = User::factory()->create(['id' => $this->members[$this->a]]);
    $base = '/events/event-'.strtolower($this->competition->event_id).'/tournaments/main-cup/matches/'.$this->match->id;

    $this->actingAs($player)->get($base)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('page.viewer.serverReport.1', 2)
            ->where('page.viewer.serverReport.2', 1)
            ->where('page.viewer.canConfirmServer', true)
            ->where('page.viewer.serverReportConfirmedByYou', false)
            ->where('page.viewer.canDispute', true));

    $this->actingAs($player)
        ->post("/tournaments/{$this->competition->id}/matches/{$this->match->id}/server-result/confirm")
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect(serverResultPending($this->match)?->confirmedPositions())->toBe([1]);
});

it('does not file a redelivered server result again once a side\'s own report replaced it', function (): void {
    app(ReportMatchResult::class)->handle($this->match->fresh(), serverConfirmEntrant($this->b), new MatchReportData(scores: [1 => 1, 2 => 2]), $this->members[$this->b]);

    event(serverResultReported($this->match, [$this->a => 2, $this->b => 1], $this->a));

    expect(serverResultPending($this->match))->toBeNull()
        ->and($this->match->fresh()->state)->toBe(MatchState::Scheduled)
        ->and(serverResultHistory($this->match))->toBe(['server_result_pending', 'reported', 'session_failed']);
});

it('does not file a redelivered server result again while the sides\' own reports are disputed', function (): void {
    app(ReportMatchResult::class)->handle($this->match->fresh(), serverConfirmEntrant($this->b), new MatchReportData(scores: [1 => 1, 2 => 2]), $this->members[$this->b]);
    app(ReportMatchResult::class)->handle($this->match->fresh(), serverConfirmEntrant($this->a), new MatchReportData(scores: [1 => 2, 2 => 1]), $this->members[$this->a]);

    expect($this->match->fresh()->isDisputed())->toBeTrue();

    event(serverResultReported($this->match, [$this->a => 2, $this->b => 1], $this->a));

    expect(serverResultPending($this->match))->toBeNull()
        ->and(serverResultHistory($this->match))->toBe(['server_result_pending', 'reported', 'reported', 'disputed', 'session_failed']);
});

it('still files a different result the game server reports after a side\'s own report replaced the first', function (): void {
    app(ReportMatchResult::class)->handle($this->match->fresh(), serverConfirmEntrant($this->b), new MatchReportData(scores: [1 => 1, 2 => 2]), $this->members[$this->b]);

    event(serverResultReported($this->match, [$this->a => 0, $this->b => 2], $this->b));

    expect(serverResultPending($this->match)?->normalisedScores())->toBe([1 => 0, 2 => 2])
        ->and(serverResultHistory($this->match))->toBe(['server_result_pending', 'reported', 'server_result_pending']);
});

it('drops a pending server result whose match was cancelled instead of handing it to the desk', function (): void {
    CompetitionMatch::withoutBrandScope()->whereKey($this->match->id)->update(['state' => MatchState::Cancelled->value]);

    $this->travel(11)->minutes();
    $this->artisan('competition:signup-tick')->assertSuccessful();
    $this->artisan('competition:signup-tick')->assertSuccessful();

    expect(serverResultPending($this->match))->toBeNull()
        ->and(serverResultHistory($this->match))->toBe(['server_result_pending']);
});

it('leaves a pending server result alone while its match is disputed: the dispute is already on the desk', function (): void {
    CompetitionMatch::withoutBrandScope()->whereKey($this->match->id)->update(['disputed_at' => now()]);

    $this->travel(11)->minutes();
    $this->artisan('competition:signup-tick')->assertSuccessful();

    expect(serverResultPending($this->match)?->escalated_at)->toBeNull()
        ->and(serverResultHistory($this->match))->toBe(['server_result_pending']);
});
