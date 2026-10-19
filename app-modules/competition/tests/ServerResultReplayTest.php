<?php

declare(strict_types=1);

use Konventix\Competition\Actions\ConfirmServerResult;
use Konventix\Competition\Actions\RecordMatchHistory;
use Konventix\Competition\Actions\RejectServerResult;
use Konventix\Competition\Actions\ReportMatchResult;
use Konventix\Competition\Actions\ScheduleMatch;
use Konventix\Competition\Data\MatchHistoryPayload;
use Konventix\Competition\Data\MatchReportData;
use Konventix\Competition\Enums\MatchHistoryKind;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\MatchSlot;

/**
 * Final review I1 (0.21.0): the redelivery guard of a game-server result
 * (`History\PlayThroughs::wasFiledBefore()`) holds for the CURRENT play-through
 * only. A replayed match (void and replay, or a reschedule) that repeats an
 * earlier play-through's score line and winner is a new result and is filed;
 * a true redelivery within the same play-through is still dropped, and a
 * dropped one leaves a note on the timeline so the desk can see it.
 */
beforeEach(function (): void {
    $this->travelTo('2026-11-21 19:40:00');
    $this->brand = $this->withBrand();
    ['match' => $this->match, 'sides' => $sides, 'members' => $this->members, 'competition' => $this->competition]
        = serverResultMatch($this->brand, ['slug' => 'main-cup'], disciplineMode: 'sides_confirm');
    [$this->a, $this->b] = array_values($sides);
    event(serverResultReported($this->match, [$this->a => 2, $this->b => 1], $this->a));
});

/** Both sides confirm the pending server result: it is recorded. */
function replayRecordByConfirmation(object $test): void
{
    foreach ([$test->a, $test->b] as $entrantId) {
        app(ConfirmServerResult::class)->handle($test->match->fresh(), Entrant::withoutBrandScope()->findOrFail($entrantId), $test->members[$entrantId]);
    }

    expect($test->match->fresh()->state)->toBe(MatchState::Finished);
}

/** What `CorrectMatchResult::void()` does to a match, as far as the timeline and the state go. */
function replayVoid(CompetitionMatch $match): void
{
    MatchSlot::withoutBrandScope()->where('competition_match_id', $match->id)->update(['score' => null]);
    $match->forceFill(['state' => MatchState::Scheduled, 'winner_entrant_id' => null, 'finished_at' => null, 'reported_at' => null])->save();

    app(RecordMatchHistory::class)->handle(
        $match,
        MatchHistoryKind::VoidedByCorrection,
        new MatchHistoryPayload(note: 'Upstream result corrected.', sourceMatchId: $match->id),
    );
}

it('files a replay with the identical score line again after a void', function (): void {
    replayRecordByConfirmation($this);
    replayVoid($this->match->fresh());

    event(serverResultReported($this->match, [$this->a => 2, $this->b => 1], $this->a));

    expect(serverResultPending($this->match)?->normalisedScores())->toBe([1 => 2, 2 => 1])
        ->and(serverResultHistory($this->match))->toBe([
            'server_result_pending', 'server_result_confirmed', 'server_result_confirmed', 'recorded',
            'voided_by_correction', 'server_result_pending',
        ]);
});

it('files a replay with the identical score line again after a reschedule', function (): void {
    app(RejectServerResult::class)->handle($this->match->fresh(), '01JDESK0000000000000000000', (string) serverResultPending($this->match)?->id);

    app(ScheduleMatch::class)->handle($this->match->fresh(), now()->addHour());

    event(serverResultReported($this->match, [$this->a => 2, $this->b => 1], $this->a));

    expect(serverResultPending($this->match)?->normalisedScores())->toBe([1 => 2, 2 => 1])
        ->and(serverResultHistory($this->match))->toBe([
            'server_result_pending', 'server_result_rejected', 'rescheduled', 'server_result_pending',
        ]);
});

it('drops the pending server result when the match is rescheduled, with a note on the timeline (#429)', function (): void {
    app(ScheduleMatch::class)->handle($this->match->fresh(), now()->addHour());

    expect(serverResultPending($this->match))->toBeNull()
        ->and(serverResultHistory($this->match))->toBe(['server_result_pending', 'server_result_rejected', 'rescheduled']);

    // The same line is a new result in the new play-through.
    event(serverResultReported($this->match, [$this->a => 2, $this->b => 1], $this->a));

    expect(serverResultPending($this->match))->not->toBeNull();
});

it('still drops a redelivery within the same play-through, and notes it once', function (): void {
    // A side's own report replaced the server's: same play-through.
    app(ReportMatchResult::class)->handle($this->match->fresh(), Entrant::withoutBrandScope()->findOrFail($this->b), new MatchReportData(scores: [1 => 1, 2 => 2]), $this->members[$this->b]);

    event(serverResultReported($this->match, [$this->a => 2, $this->b => 1], $this->a));
    event(serverResultReported($this->match, [$this->a => 2, $this->b => 1], $this->a));

    expect(serverResultPending($this->match))->toBeNull()
        ->and(serverResultHistory($this->match))->toBe(['server_result_pending', 'reported', 'session_failed']);
});

it('still drops a redelivery after the desk rejected the result, as before, and notes it once', function (): void {
    app(RejectServerResult::class)->handle($this->match->fresh(), '01JDESK0000000000000000000', (string) serverResultPending($this->match)?->id);

    event(serverResultReported($this->match, [$this->a => 2, $this->b => 1], $this->a));
    event(serverResultReported($this->match, [$this->a => 2, $this->b => 1], $this->a));

    expect(serverResultPending($this->match))->toBeNull()
        ->and($this->match->fresh()->state)->toBe(MatchState::Scheduled)
        ->and(serverResultHistory($this->match))->toBe(['server_result_pending', 'server_result_rejected', 'session_failed']);
});
