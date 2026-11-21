<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Competition\Actions\RecordResultAtDesk;
use Konventix\Competition\Actions\WithdrawEntrant;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Enums\WithdrawalReason;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\MatchConnection;
use Konventix\Competition\Models\MatchSlot;
use Konventix\Competition\Models\Stage;

/**
 * #822 (SX31 support request "Freilos im Loser-Bracket"): in an elimination
 * bracket a match with one side whose every empty slot sits behind a finished
 * match that delivered nobody is a bye nobody can ever fill. It is settled for
 * the lone side at once, and the walk goes on, instead of waiting until the
 * desk notices — 2 h 44 min and 16 h in SX31's losers' brackets. Round one's
 * byes are settled by the stage's first real result, so the seeding stays
 * open until then.
 *
 * Helpers prefixed `byeTest` (process-global, `.ai/rules/tests.md`).
 */
function byeTestOpen(Stage $stage): array
{
    return CompetitionMatch::query()->where('stage_id', $stage->getKey())
        ->whereIn('state', [MatchState::Pending->value, MatchState::Scheduled->value, MatchState::Live->value])
        ->orderByRaw("CASE bracket WHEN 'winners' THEN 1 WHEN 'losers' THEN 2 WHEN 'grand_final' THEN 3 ELSE 0 END")
        ->orderBy('round')->orderBy('position')->get()->all();
}

/** Open matches that are byes nobody can fill: one side, every empty slot behind finished feeders. */
function byeTestDeadByes(Stage $stage): array
{
    $dead = [];

    foreach (byeTestOpen($stage) as $match) {
        $sides = competitionSidesOf($match);
        $slots = MatchSlot::query()->where('competition_match_id', $match->id)->pluck('position')->all();

        if (count($sides) !== 1) {
            continue;
        }

        $alive = false;

        foreach (array_diff($slots, array_keys($sides)) as $position) {
            $feeders = MatchConnection::query()->where('target_match_id', $match->id)->where('target_slot', $position)->pluck('source_match_id')->all();
            $alive = $alive || $feeders === [] || CompetitionMatch::query()->whereIn('id', $feeders)->where('state', '!=', MatchState::Finished->value)->exists();
        }

        if (! $alive) {
            $dead[] = "{$match->bracket} {$match->round}/{$match->position}";
        }
    }

    return $dead;
}

/** The desk records the first open match that has two sides, slot 1 winning 2:0. */
function byeTestPlayOne(Stage $stage): bool
{
    foreach (byeTestOpen($stage) as $match) {
        $sides = competitionSidesOf($match);

        if (count($sides) === 2) {
            $scores = [];
            foreach ($sides as $position => $entrantId) {
                $scores[$position] = $position === array_key_first($sides) ? 2 : 0;
            }
            app(RecordResultAtDesk::class)->handle($match->fresh(), $scores, $sides[array_key_first($sides)], (string) Str::ulid());

            return true;
        }
    }

    return false;
}

it('settles every bye of a double elimination as soon as nobody can fill it, and plays it to the end', function (int $field): void {
    $this->withBrand();
    [$competition] = competitionFieldWithRosters($field);
    $stage = competitionGeneratedStage($competition, 'double_elimination');

    // Before any result the seeding stays open: round one's byes wait.
    $openersWithOneSide = collect(byeTestOpen($stage))->filter(fn ($m) => $m->round === 1 && $m->bracket === 'winners' && count(competitionSidesOf($m)) === 1)->count();
    expect($openersWithOneSide)->toBe((int) (2 ** ceil(log($field, 2))) - $field);

    $played = 0;
    while (byeTestPlayOne($stage)) {
        $played++;
        expect(byeTestDeadByes($stage))->toBe([], "after result {$played}");
        expect($played)->toBeLessThan(4 * $field);
    }

    // Nothing is left that a person would have to push on by hand: what is still open is waiting for nobody.
    $grandFinal = CompetitionMatch::query()->where('stage_id', $stage->getKey())->where('bracket', 'grand_final')->orderBy('round')->first();
    expect($grandFinal->state)->toBe(MatchState::Finished)
        ->and(collect(byeTestOpen($stage))->filter(fn ($m) => count(competitionSidesOf($m)) === 1)->all())->toBe([]);
})->with([5, 6, 14, 15]);

it('settles a single elimination\'s round-one byes with its first result', function (): void {
    $this->withBrand();
    [$competition] = competitionFieldWithRosters(5);
    $stage = competitionGeneratedStage($competition);

    expect(competitionMatchAt($stage, 1, 1)->state)->toBe(MatchState::Pending);

    byeTestPlayOne($stage);

    // r1 p1, p3, p4 were byes for seeds 1, 2, 3: all settled, each winner in round two.
    foreach ([1, 3, 4] as $position) {
        $bye = competitionMatchAt($stage, 1, $position);
        expect($bye->state)->toBe(MatchState::Finished)
            ->and($bye->winner_entrant_id)->toBe(array_values(competitionSidesOf($bye))[0]);
    }
    expect(byeTestDeadByes($stage))->toBe([]);
});

it('gives a withdrawn team no bye: the match closes with no winner', function (): void {
    $this->withBrand();
    [$competition, $entrants] = competitionFieldWithRosters(5);
    $stage = competitionGeneratedStage($competition);
    $seedOne = array_values(competitionSidesOf(competitionMatchAt($stage, 1, 1)))[0];
    $withdrawn = collect($entrants)->firstWhere('id', $seedOne);

    app(WithdrawEntrant::class)->handle($withdrawn->refresh(), WithdrawalReason::OrganizerWithdrew);
    byeTestPlayOne($stage);

    $bye = competitionMatchAt($stage, 1, 1);
    expect($bye->state)->toBe(MatchState::Finished)
        ->and($bye->winner_entrant_id)->toBeNull();
});
