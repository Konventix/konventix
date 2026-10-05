<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Competition\Actions\AdvanceBracket;
use Konventix\Competition\Actions\CancelCompetition;
use Konventix\Competition\Actions\CorrectMatchResult;
use Konventix\Competition\Actions\RecordMatchResult;
use Konventix\Competition\Actions\RegenerateBracket;
use Konventix\Competition\Actions\ResetStage;
use Konventix\Competition\Actions\ScheduleMatch;
use Konventix\Competition\Events\MatchCancelled;
use Konventix\Competition\Events\MatchScheduled;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;

/**
 * `MatchCancelled` (GameOps design §9.3, D-GOP-11): the retraction of
 * `MatchScheduled` the 0.9.0 review asked for (competition design §14).
 * One test per path, each asserting the event goes out exactly once, only
 * for a match that was announced, and clears `announced_at`. GameOps
 * releases the server on it.
 *
 * Helper names prefixed — Pest helpers are process-global
 * (.ai/rules/tests.md).
 */
function cancelledTestPlay(CompetitionMatch $match, int $winningPosition = 1): string
{
    $sides = competitionSidesOf($match);
    $winnerId = $sides[$winningPosition];
    $scores = [];

    foreach ($sides as $position => $entrantId) {
        $scores[$entrantId] = $position === $winningPosition ? 2 : 0;
    }

    app(RecordMatchResult::class)->handle($match, $scores, $winnerId);
    app(AdvanceBracket::class)->handle($match->fresh());

    return $winnerId;
}

it('retracts the announced matches of a redraw, and only those, on ResetStage', function (): void {
    $this->withBrand();
    [$competition] = competitionFieldWithRosters(4);
    $stage = competitionGeneratedStage($competition);
    $announced = competitionMatchAt($stage, 1, 1);
    app(ScheduleMatch::class)->handle($announced, now()->addHour());

    Event::fake([MatchCancelled::class]);

    app(ResetStage::class)->handle($stage->fresh());

    Event::assertDispatchedTimes(MatchCancelled::class, 1);
    Event::assertDispatched(MatchCancelled::class, fn (MatchCancelled $event): bool => $event->matchId === (string) $announced->getKey()
        && $event->competitionId === (string) $competition->getKey()
        && $event->brandId === $competition->brand_id
        && $event->reason === 'redrawn');
});

it('retracts the announced matches of a redraw on RegenerateBracket, and announces nothing for the new untimed draw', function (): void {
    $this->withBrand();
    [$competition] = competitionFieldWithRosters(4);
    $stage = competitionGeneratedStage($competition);
    app(ScheduleMatch::class)->handle(competitionMatchAt($stage, 1, 2), now()->addHour());

    Event::fake([MatchCancelled::class, MatchScheduled::class]);

    app(RegenerateBracket::class)->handle($stage->fresh());

    Event::assertDispatchedTimes(MatchCancelled::class, 1);
    Event::assertDispatched(MatchCancelled::class, fn (MatchCancelled $event): bool => $event->reason === 'redrawn');
    Event::assertNotDispatched(MatchScheduled::class);
});

it('retracts an announced, unplayed match whose side a correction removed', function (): void {
    $this->withBrand();
    [$competition] = competitionFieldWithRosters(8);
    $stage = competitionGeneratedStage($competition);

    foreach ([1, 2, 3, 4] as $position) {
        cancelledTestPlay(competitionMatchAt($stage, 1, $position));
    }

    cancelledTestPlay(competitionMatchAt($stage, 2, 1));
    cancelledTestPlay(competitionMatchAt($stage, 2, 2));

    // The final has both sides and a time, and is not played: announced.
    $final = competitionMatchAt($stage, 3, 1);
    app(ScheduleMatch::class)->handle($final, now()->addHour());
    expect($final->refresh()->announced_at)->not->toBeNull();

    $first = competitionMatchAt($stage, 1, 1);
    [$a, $b] = array_values(competitionSidesOf($first));

    Event::fake([MatchCancelled::class]);

    // Derivation (CorrectionCascadeTest "walks the whole tail"): B now wins
    // match 1, the played semifinal is voided (never announced: no time),
    // its winner is gone, so the final's slot 1 is emptied — retracted.
    app(CorrectMatchResult::class)->handle(
        $first->fresh(),
        [$a => 0, $b => 2],
        $b,
        correctedByUserId: (string) Str::ulid(),
        note: 'Falsche Seite eingetragen.',
    );

    Event::assertDispatchedTimes(MatchCancelled::class, 1);
    Event::assertDispatched(MatchCancelled::class, fn (MatchCancelled $event): bool => $event->matchId === (string) $final->getKey()
        && $event->reason === 'side_removed');
    expect($final->refresh()->announced_at)->toBeNull();
});

it('retracts a voided match before it is announced again', function (): void {
    $this->withBrand();
    [$competition] = competitionFieldWithRosters(4);
    $stage = competitionGeneratedStage($competition);
    $final = competitionMatchAt($stage, 2, 1);

    // Timed first, announced when its second side arrives (§14).
    app(ScheduleMatch::class)->handle($final, now()->addHours(3));
    $first = competitionMatchAt($stage, 1, 1);
    cancelledTestPlay($first);
    cancelledTestPlay(competitionMatchAt($stage, 1, 2));
    cancelledTestPlay($final->fresh());

    $order = [];
    Event::listen(MatchCancelled::class, function (MatchCancelled $event) use (&$order): void {
        $order[] = 'cancelled:'.$event->reason;
    });
    Event::listen(MatchScheduled::class, function (MatchScheduled $event) use (&$order): void {
        $order[] = 'scheduled';
    });

    [$a, $b] = array_values(competitionSidesOf($first->fresh()));

    app(CorrectMatchResult::class)->handle(
        $first->fresh(),
        [$a => 0, $b => 2],
        $b,
        correctedByUserId: (string) Str::ulid(),
        note: 'Ergebnis vertauscht.',
    );

    // Derivation: the final was played on the old result, so it is voided
    // (§8.5); it keeps its time and both sides, so it is on again — the old
    // announcement is retracted first, then the new one goes out.
    expect($order)->toBe(['cancelled:voided', 'scheduled'])
        ->and($final->refresh()->announced_at)->not->toBeNull();
});

it('retracts the announced, unfinished matches of a cancelled competition and leaves the finished ones', function (): void {
    $this->withBrand();
    [$competition] = competitionFieldWithRosters(4);
    $stage = competitionGeneratedStage($competition);
    $finished = competitionMatchAt($stage, 1, 1);
    $open = competitionMatchAt($stage, 1, 2);
    app(ScheduleMatch::class)->handle($finished, now()->addHour());
    app(ScheduleMatch::class)->handle($open, now()->addHour());
    cancelledTestPlay($finished->fresh());

    Event::fake([MatchCancelled::class]);

    app(CancelCompetition::class)->handle(Competition::query()->findOrFail($competition->getKey()));

    Event::assertDispatchedTimes(MatchCancelled::class, 1);
    Event::assertDispatched(MatchCancelled::class, fn (MatchCancelled $event): bool => $event->matchId === (string) $open->getKey()
        && $event->reason === 'cancelled');
});

it('never retracts a match nobody announced', function (): void {
    $this->withBrand();
    [$competition] = competitionFieldWithRosters(4);
    $stage = competitionGeneratedStage($competition);

    Event::fake([MatchCancelled::class]);

    app(ResetStage::class)->handle($stage->fresh());

    Event::assertNotDispatched(MatchCancelled::class);
});
