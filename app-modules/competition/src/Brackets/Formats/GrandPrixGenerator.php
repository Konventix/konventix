<?php

declare(strict_types=1);

namespace Konventix\Competition\Brackets\Formats;

use InvalidArgumentException;
use Konventix\Competition\Brackets\FormatGenerator;
use Konventix\Competition\Brackets\Plan\BracketPlan;
use Konventix\Competition\Brackets\Plan\PlannedMatch;
use Konventix\Competition\Data\GrandPrixSettings;
use Konventix\Competition\Enums\GrandPrixLobbyDraw;
use Random\Randomizer;

/**
 * Grand Prix: races with n drivers (D-CMP-52, ADR-0097).
 *
 * A race is one match with n slots; the match's `round` is the race number
 * and its `position` the lobby, which is how the board counts rounds and how
 * fixed lobbies stay recognisable from race to race. No progression graph:
 * like a league, the stage is decided by its table.
 *
 * ## Lobbies
 *
 * A field of `F` drivers fills `L = ceil(F / n)` lobbies whose sizes differ by
 * at most one (never more than n), so a field that does not divide evenly
 * still races instead of being refused. Three ways to fill them (D-CMP-54):
 *
 * - **seeded**: snake distribution over the seed order — every lobby gets one
 *   driver of each strength band, the same balance argument as the group
 *   stage's serpentine (SPEC "Bracket mathematics");
 * - **random**: shuffle, then cut into consecutive blocks;
 * - **standings** (reshuffled stages, from the second race on): sort by the
 *   table and cut into consecutive blocks, so equally strong drivers race
 *   each other. The first race has no table yet and is seeded.
 *
 * ## Fixed against reshuffled
 *
 * A *fixed* stage draws its lobbies once and plans all R races now, the same
 * drivers in the same lobby each time. A *reshuffled* stage can only plan the
 * first race: the lobbies of race r+1 depend on a table that does not exist
 * yet (and, for `random`, a fresh draw is the point), exactly as a Swiss round
 * is paired when the previous one is in. `DrawNextRace` plans the rest through
 * {@see lobbiesFor()}.
 *
 * The randomness is injectable so the property tests can pin a draw; a
 * production draw is never reproducible, so "draw again" really draws again.
 */
final class GrandPrixGenerator implements FormatGenerator
{
    public function __construct(
        private readonly ?Randomizer $randomizer = null,
    ) {}

    public function key(): string
    {
        return 'grand_prix';
    }

    /**
     * @return array<string, mixed>
     */
    public function defaults(): array
    {
        return GrandPrixSettings::ofStageSettings(null)->toStageSettings();
    }

    /**
     * @param  list<string>  $entrantIds  in seed order
     * @param  array<string, mixed>  $settings
     */
    public function generate(array $entrantIds, array $settings = []): BracketPlan
    {
        if (count($entrantIds) < 2) {
            throw new InvalidArgumentException('A Grand Prix needs at least two drivers.');
        }

        $rules = GrandPrixSettings::ofStageSettings($settings);
        $lobbies = $this->lobbiesFor($entrantIds, $rules, firstRace: true);
        $races = $rules->isFixed() ? $rules->races : 1;

        $matches = [];

        for ($race = 1; $race <= $races; $race++) {
            foreach ($lobbies as $index => $drivers) {
                $matches[] = $this->match($race, $index + 1, $drivers);
            }
        }

        return new BracketPlan(matches: $matches);
    }

    /**
     * The lobbies of one race.
     *
     * @param  list<string>  $order  the seed order, or the standings order from the second race of a `standings` draw
     * @return list<list<string>>
     */
    public function lobbiesFor(array $order, GrandPrixSettings $rules, bool $firstRace): array
    {
        $count = $rules->lobbyCount(count($order));

        $draw = match (true) {
            $rules->lobbyDraw === GrandPrixLobbyDraw::Standings && $firstRace => GrandPrixLobbyDraw::Seeded,
            default => $rules->lobbyDraw,
        };

        return match ($draw) {
            GrandPrixLobbyDraw::Seeded => $this->snake($order, $count),
            GrandPrixLobbyDraw::Random => $this->blocks($this->shuffled($order), $count),
            GrandPrixLobbyDraw::Standings => $this->blocks($order, $count),
        };
    }

    /**
     * One race as a planned match: the drivers in slots 1..m.
     *
     * @param  list<string>  $drivers
     */
    public function match(int $race, int $lobby, array $drivers): PlannedMatch
    {
        $slots = [];

        foreach ($drivers as $index => $entrantId) {
            $slots[$index + 1] = $entrantId;
        }

        return new PlannedMatch(ref: sprintf('r%d-l%d', $race, $lobby), round: $race, position: $lobby, entrantIds: $slots);
    }

    /**
     * The lobby's letter on the pages: A, B … Z, AA.
     */
    public static function lobbyLabel(int $position): string
    {
        $label = '';

        for ($n = $position; $n > 0; $n = intdiv($n - 1, 26)) {
            $label = chr(65 + ($n - 1) % 26).$label;
        }

        return $label;
    }

    /**
     * Snake (boustrophedon) distribution over `$count` lobbies: left to
     * right, then right to left. Sizes differ by at most one.
     *
     * @param  list<string>  $order
     * @return list<list<string>>
     */
    private function snake(array $order, int $count): array
    {
        $lobbies = array_fill(0, $count, []);
        $index = 0;
        $step = 1;

        foreach ($order as $entrantId) {
            $lobbies[$index][] = $entrantId;

            if ($index + $step < 0 || $index + $step >= $count) {
                $step = -$step;
            } else {
                $index += $step;
            }
        }

        return $lobbies;
    }

    /**
     * Consecutive blocks of balanced sizes: the first `F mod L` lobbies take
     * one driver more.
     *
     * @param  list<string>  $order
     * @return list<list<string>>
     */
    private function blocks(array $order, int $count): array
    {
        $base = intdiv(count($order), $count);
        $extra = count($order) % $count;
        $lobbies = [];
        $offset = 0;

        for ($index = 0; $index < $count; $index++) {
            $size = $base + ($index < $extra ? 1 : 0);
            $lobbies[] = array_slice($order, $offset, $size);
            $offset += $size;
        }

        return $lobbies;
    }

    /**
     * @param  list<string>  $order
     * @return list<string>
     */
    private function shuffled(array $order): array
    {
        /** @var list<string> */
        return ($this->randomizer ?? new Randomizer)->shuffleArray($order);
    }
}
