<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Events\MatchFinished;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\MatchHistoryEntry;
use Konventix\Competition\Models\MatchResultReport;
use Konventix\Competition\Models\Stage;

/**
 * Spec A8, the desk's side: `desk_confirm` files a game-server result
 * straight into the desk's queue, `sides_confirm` after the window. The desk
 * confirms (recorded through `RecordResultAtDesk`) or rejects (a history
 * note; the match is left to normal reporting).
 */
beforeEach(function (): void {
    $this->travelTo('2026-11-21 19:40:00');
    $this->brand = $this->withBrand();
    ['match' => $this->match, 'sides' => $sides, 'competition' => $this->competition] = serverResultMatch($this->brand, disciplineMode: 'desk_confirm');
    [$this->a, $this->b] = array_values($sides);
    event(serverResultReported($this->match, [$this->a => 2, $this->b => 1], $this->a));
    [, $this->desk] = competitionOperator(['platform.access-admin', 'competition.view-competitions', 'competition.record-results']);
});

/** The id of the match's pending game-server report, as the desk's row carries it. */
function serverResultReportId(CompetitionMatch $match): string
{
    return (string) serverResultPending($match)?->id;
}

it('lists the server result in the desk\'s queue', function (): void {
    $this->actingAs($this->desk)
        ->get("http://admin.tournaments.test/admin/competitions/{$this->competition->id}/desk")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/competitions/desk/Desk')
            ->has('desk.serverResults', 1)
            ->where('desk.serverResults.0.matchId', $this->match->id)
            ->where('desk.serverResults.0.reportId', serverResultReportId($this->match))
            ->where('desk.serverResults.0.scores.1', 2)
            ->where('desk.serverResults.0.scores.2', 1));
});

it('lists the server result with its stage, sides and named winner while another stage is on screen (#429)', function (): void {
    $other = Stage::factory()->format('single_elimination')->create(['competition_id' => $this->competition->getKey(), 'sequence' => 2, 'name' => 'Finals']);
    $firstStageId = $this->match->stage_id;

    $this->actingAs($this->desk)
        ->get("http://admin.tournaments.test/admin/competitions/{$this->competition->id}/desk?stage={$other->id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('desk.stage.id', $other->id)
            ->has('desk.serverResults', 1)
            ->where('desk.serverResults.0.matchId', $this->match->id)
            ->where('desk.serverResults.0.stageName', Stage::withoutBrandScope()->findOrFail($firstStageId)->name)
            ->has('desk.serverResults.0.sides', 2)
            ->where('desk.serverResults.0.disputed', false)
            ->where('desk.serverResults.0.winnerName', fn (string $name): bool => $name !== ''));
});

it('keeps a result out of the queue once its match is cancelled, though it was filed already escalated', function (): void {
    CompetitionMatch::withoutBrandScope()->whereKey($this->match->id)->update(['state' => MatchState::Cancelled->value]);

    // The tick never sees a `desk_confirm` report (it is escalated on filing),
    // so the report is still there; the queue must not show it.
    expect(serverResultPending($this->match))->not->toBeNull();

    $this->actingAs($this->desk)
        ->get("http://admin.tournaments.test/admin/competitions/{$this->competition->id}/desk")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->has('desk.serverResults', 0));
});

it('records a confirmed server result through the desk, once', function (): void {
    Event::fake([MatchFinished::class]);
    $url = "http://admin.tournaments.test/admin/competition-matches/{$this->match->id}/server-result/confirm";

    $reportId = serverResultReportId($this->match);

    $this->actingAs($this->desk)->post($url, ['reportId' => $reportId])->assertSessionHasNoErrors()->assertRedirect();
    $this->actingAs($this->desk)->post($url, ['reportId' => $reportId])->assertSessionHasErrors('desk');

    $match = $this->match->fresh();
    expect($match->state)->toBe(MatchState::Finished)
        ->and($match->winner_entrant_id)->toBe($this->a)
        ->and(serverResultPending($match))->toBeNull()
        ->and(serverResultHistory($match))->toBe(['server_result_pending', 'server_result_confirmed', 'recorded']);
    Event::assertDispatchedTimes(MatchFinished::class, 1);
});

it('records a tied knockout score at the desk for the winner the server named (#429)', function (): void {
    $this->actingAs($this->desk)->post("http://admin.tournaments.test/admin/competition-matches/{$this->match->id}/server-result/reject", ['reportId' => serverResultReportId($this->match)])->assertSessionHasNoErrors();
    event(serverResultReported($this->match, [$this->a => 1, $this->b => 1], $this->b));

    $this->actingAs($this->desk)
        ->post("http://admin.tournaments.test/admin/competition-matches/{$this->match->id}/server-result/confirm", ['reportId' => serverResultReportId($this->match)])
        ->assertSessionHasNoErrors();

    expect($this->match->fresh()->state)->toBe(MatchState::Finished)
        ->and($this->match->fresh()->winner_entrant_id)->toBe($this->b);
});

it('rejects a server result with a note and leaves the match to normal reporting', function (): void {
    $this->actingAs($this->desk)
        ->post("http://admin.tournaments.test/admin/competition-matches/{$this->match->id}/server-result/reject", ['reportId' => serverResultReportId($this->match), 'note' => 'Server crashed in map 2.'])
        ->assertSessionHasNoErrors();

    $entry = MatchHistoryEntry::withoutBrandScope()->where('competition_match_id', $this->match->id)->orderByDesc('created_at')->orderByDesc('id')->first();

    expect($this->match->fresh()->state)->toBe(MatchState::Scheduled)
        ->and(serverResultPending($this->match))->toBeNull()
        ->and(serverResultHistory($this->match))->toBe(['server_result_pending', 'server_result_rejected'])
        ->and($entry->payloadData()->note)->toBe('Server crashed in map 2.');
});

it('does not file the same result again when the game server redelivers it after the desk rejected it', function (): void {
    $this->actingAs($this->desk)
        ->post("http://admin.tournaments.test/admin/competition-matches/{$this->match->id}/server-result/reject", ['reportId' => serverResultReportId($this->match)])
        ->assertSessionHasNoErrors();

    event(serverResultReported($this->match, [$this->a => 2, $this->b => 1], $this->a));

    expect(serverResultPending($this->match))->toBeNull()
        ->and(serverResultHistory($this->match))->toBe(['server_result_pending', 'server_result_rejected', 'session_failed']);
});

it('refuses a console account without RecordResults', function (): void {
    [, $viewer] = competitionOperator(['platform.access-admin', 'competition.view-competitions'], host: 'admin.tournaments.test');

    $body = ['reportId' => serverResultReportId($this->match)];

    $this->actingAs($viewer)
        ->post("http://admin.tournaments.test/admin/competition-matches/{$this->match->id}/server-result/confirm", $body)
        ->assertForbidden();

    $this->actingAs($viewer)
        ->post("http://admin.tournaments.test/admin/competition-matches/{$this->match->id}/server-result/reject", $body)
        ->assertForbidden();

    expect(serverResultPending($this->match))->not->toBeNull();
});

it('sends the desk to the dispute instead when the match is disputed', function (): void {
    $this->match->forceFill(['disputed_at' => now()])->save();

    $this->actingAs($this->desk)
        ->post("http://admin.tournaments.test/admin/competition-matches/{$this->match->id}/server-result/confirm", ['reportId' => serverResultReportId($this->match)])
        ->assertSessionHasErrors('desk');

    expect($this->match->fresh()->state)->toBe(MatchState::Scheduled);
});

it('refuses a confirm or reject that names a report which is no longer the pending one, recording nothing', function (): void {
    $staleId = serverResultReportId($this->match);
    $base = "http://admin.tournaments.test/admin/competition-matches/{$this->match->id}/server-result";

    // Another desk user rejected it; the server then reports a different score line.
    $this->actingAs($this->desk)->post("{$base}/reject", ['reportId' => $staleId])->assertSessionHasNoErrors();
    event(serverResultReported($this->match, [$this->a => 0, $this->b => 3], $this->b));

    $newId = serverResultReportId($this->match);
    expect($newId)->not->toBe($staleId);

    $this->actingAs($this->desk)->post("{$base}/confirm", ['reportId' => $staleId])->assertSessionHasErrors('desk');
    $this->actingAs($this->desk)->post("{$base}/reject", ['reportId' => $staleId])->assertSessionHasErrors('desk');

    expect($this->match->fresh()->state)->toBe(MatchState::Scheduled)
        ->and(serverResultReportId($this->match))->toBe($newId)
        ->and(serverResultHistory($this->match))->toBe(['server_result_pending', 'server_result_rejected', 'server_result_pending']);
});

it('needs the report id', function (): void {
    $this->actingAs($this->desk)
        ->post("http://admin.tournaments.test/admin/competition-matches/{$this->match->id}/server-result/confirm")
        ->assertSessionHasErrors('reportId');

    expect($this->match->fresh()->state)->toBe(MatchState::Scheduled);
});

it('refuses a confirm on a report the sides still own (not escalated)', function (): void {
    MatchResultReport::withoutBrandScope()->whereKey(serverResultReportId($this->match))->update(['escalated_at' => null]);

    $this->actingAs($this->desk)
        ->post("http://admin.tournaments.test/admin/competition-matches/{$this->match->id}/server-result/confirm", ['reportId' => serverResultReportId($this->match)])
        ->assertSessionHasErrors('desk');

    expect($this->match->fresh()->state)->toBe(MatchState::Scheduled)
        ->and(serverResultPending($this->match))->not->toBeNull();
});
