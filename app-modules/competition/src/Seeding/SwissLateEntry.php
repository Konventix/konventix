<?php

declare(strict_types=1);

namespace Konventix\Competition\Seeding;

use Konventix\Competition\Enums\StageEntrySource;
use Konventix\Competition\Enums\StageFormat;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\Stage;

/**
 * Late entry into a running Swiss stage (#793, D-CMP-64).
 *
 * A Swiss stage freezes its field when it is drawn (`drawn_entrant_ids`).
 * Chess at a LAN has people who arrive after round one, so the organizer may
 * switch on "late entry until round N" per stage (default off). The rules,
 * all one reading shared by `AddEntrant` (the door), the desk (the explanation)
 * and the standings (the scoring):
 *
 * - **N is the last round a latecomer may first play in** (D-CMP-68): with
 *   N = 2 somebody added while round one is on, or between rounds one and two,
 *   plays from round two; once round two is paired, round three is the
 *   earliest they could play and the door is shut. Round one is the draw, so
 *   N below 2 means nothing.
 * - **They play from the next round that is not paired yet**
 *   (`SwissRounds::progress()->round + 1`), and that number is stored on the
 *   stage (`entry_rounds`). Every earlier round is a *missed* round, scored by
 *   the stage's `missed_round_points` (0 or a half point) and for Buchholz
 *   like a bye; it is not a bye, which scores a win (D-CMP-66).
 * - **Only the first stage of a competition, fed by signup, is open** to it. A
 *   later Swiss stage takes its field from the stage before; adding somebody
 *   to it behind the previous stage's table would be a different tournament.
 *
 * Escapes `BrandScope`: the desk runs on the admin host.
 */
final class SwissLateEntry
{
    public function __construct(
        private readonly SwissRounds $rounds,
    ) {}

    /** The configured limit, or null when late entry is off for the stage. */
    public static function untilRound(Stage $stage): ?int
    {
        $limit = (int) (($stage->settings ?? [])['late_entry_until_round'] ?? 0);

        return $limit >= 2 ? $limit : null;
    }

    /** What a missed round scores: 0, or 0.5 when the stage says so. */
    public static function missedRoundPoints(Stage $stage): float
    {
        return (float) (($stage->settings ?? [])['missed_round_points'] ?? 0) >= 0.5 ? 0.5 : 0.0;
    }

    /**
     * The stage a late entry of this competition would join: the drawn Swiss
     * first stage that takes its field from signup, while no later stage is
     * drawn. Null where the competition has no such stage.
     */
    public function stageOf(Competition $competition): ?Stage
    {
        /** @var Stage|null $first */
        $first = Stage::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->where('competition_id', $competition->getKey())
            ->orderBy('sequence')
            ->orderBy('id')
            ->first();

        if ($first === null
            || $first->format !== StageFormat::Swiss->value
            || $first->entry_source !== StageEntrySource::Signup
            || ! $first->isGenerated()) {
            return null;
        }

        $laterDrawn = Stage::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->where('competition_id', $competition->getKey())
            ->where('sequence', '>', $first->sequence)
            ->whereNotNull('generated_at')
            ->exists();

        return $laterDrawn ? null : $first;
    }

    /** The round a latecomer added now would first play in. */
    public function nextRound(Stage $stage): int
    {
        return $this->rounds->progress($stage)->round + 1;
    }

    /**
     * Why a late entry is refused, as the desk's sentence, or null when it
     * may join.
     */
    public function refusal(Stage $stage): ?string
    {
        return self::reason(self::untilRound($stage), $this->nextRound($stage), $this->rounds->totalRounds($stage));
    }

    /**
     * The one wording of "why not", from the three numbers it depends on: the
     * stage's limit (null when off), the round a newcomer would first play in
     * and the stage's round count. `SwissRounds::progress()` asks it for the
     * desk's panel, `refusal()` for the door and the Entrants page, so the
     * sentences cannot drift apart (#797).
     */
    public static function reason(?int $limit, int $next, int $total): ?string
    {
        if ($limit === null) {
            return __('Late entry is not switched on for this stage. Set "Late entry until round" on the stage first.');
        }

        if ($next > $total) {
            return __('All rounds are paired; nobody can join any more.');
        }

        if ($next > $limit) {
            return __('Late entry ended with round :limit; round :next is the next to pair.', [
                'limit' => (string) $limit,
                'next' => (string) $next,
            ]);
        }

        return null;
    }

    /**
     * Puts the entrant into the stage's field from the next unpaired round.
     * Under the competition's lock, in the caller's transaction; the caller
     * has asked `refusal()` and recomputes the table (`CalculateStandings` is
     * an Action, which a service does not resolve).
     *
     * @return int the round they first play in
     */
    public function admit(Stage $stage, Entrant $entrant): int
    {
        /** @var Stage $locked */
        $locked = Stage::withoutBrandScope()->whereKey($stage->getKey())->lockForUpdate()->firstOrFail();

        $round = $this->nextRound($locked);
        $id = (string) $entrant->getKey();

        $drawn = array_map(strval(...), $locked->drawn_entrant_ids ?? []);
        $entryRounds = $locked->entry_rounds ?? [];

        if (! in_array($id, $drawn, true)) {
            $drawn[] = $id;
        }

        $entryRounds[$id] = $round;

        $locked->forceFill(['drawn_entrant_ids' => $drawn, 'entry_rounds' => $entryRounds])->save();

        return $round;
    }
}
