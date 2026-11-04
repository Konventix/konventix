<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Estimation;

use Konventix\Competition\Brackets\FormatRegistry;
use Konventix\Competition\Brackets\Formats\DoubleEliminationGenerator;
use Konventix\Competition\Brackets\Formats\SwissGenerator;
use Konventix\Competition\Data\GrandPrixSettings;
use Konventix\Competition\Enums\StageFormat;

/**
 * How many rounds a stage has and how many real matches each holds (board
 * design §5.1). Undrawn, the stage's own pure generator runs on placeholder
 * entrants — so the estimate and the draw never disagree on the shape;
 * drawn, the real matches are counted. Byes (a round-one match with exactly
 * one known side) are excluded. Swiss, which pairs one round at a time,
 * always takes `total_rounds` (else `ceil(log2 n)`) rounds of `floor(n/2)`.
 */
final class RoundShapeReader
{
    public function __construct(
        private readonly FormatRegistry $formats,
    ) {}

    /**
     * @param  array<string, mixed>  $settings
     * @return list<RoundShape>
     */
    public function planned(StageFormat $format, array $settings, int $entrantCount): array
    {
        if (! $format->producesMatches() || $entrantCount < 2) {
            return [];
        }

        if ($format === StageFormat::Swiss) {
            return $this->swiss($settings, $entrantCount);
        }

        if ($format === StageFormat::GrandPrix) {
            return $this->grandPrix($settings, $entrantCount);
        }

        $generator = $this->formats->get($format->value);
        $placeholders = array_map(static fn (int $i): string => 'p'.$i, range(1, $entrantCount));
        $plan = $generator->generate($placeholders, array_merge($generator->defaults(), $settings));

        $cells = [];

        foreach ($plan->matches as $match) {
            $known = count(array_filter($match->entrantIds, static fn (?string $id): bool => $id !== null));
            $cells[] = ['bracket' => $match->bracket, 'round' => $match->round, 'bye' => $known === 1];
        }

        return $this->shape($cells);
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  list<array{bracket: string|null, round: int, bye: bool}>  $matches
     * @return list<RoundShape>
     */
    public function drawn(StageFormat $format, array $settings, int $fieldSize, array $matches): array
    {
        if ($format === StageFormat::Swiss) {
            return $fieldSize < 2 ? [] : $this->swiss($settings, $fieldSize);
        }

        if ($format === StageFormat::GrandPrix) {
            return $fieldSize < 2 ? [] : $this->grandPrix($settings, $fieldSize);
        }

        return $this->shape($matches);
    }

    /**
     * A Grand Prix always holds `races` rounds of one race per lobby, drawn up
     * front or, for a reshuffled stage, one round at a time (D-CMP-54).
     *
     * @param  array<string, mixed>  $settings
     * @return list<RoundShape>
     */
    private function grandPrix(array $settings, int $entrantCount): array
    {
        $rules = GrandPrixSettings::ofStageSettings($settings);
        $shapes = [];

        for ($round = 1; $round <= $rules->races; $round++) {
            $shapes[] = new RoundShape(
                key: RoundShape::keyFor(null, $round),
                bracket: null,
                brackets: [null],
                round: $round,
                wave: $round,
                matchCount: $rules->lobbyCount($entrantCount),
                distanceFromFinal: $rules->races - $round,
            );
        }

        return $shapes;
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return list<RoundShape>
     */
    private function swiss(array $settings, int $entrantCount): array
    {
        $rounds = (int) ($settings['total_rounds'] ?? 0) ?: SwissGenerator::roundsFor($entrantCount);
        $shapes = [];

        for ($round = 1; $round <= $rounds; $round++) {
            $shapes[] = new RoundShape(
                key: RoundShape::keyFor(null, $round),
                bracket: null,
                brackets: [null],
                round: $round,
                wave: $round,
                matchCount: intdiv($entrantCount, 2),
                distanceFromFinal: $rounds - $round,
            );
        }

        return $shapes;
    }

    /**
     * @param  list<array{bracket: string|null, round: int, bye: bool}>  $cells
     * @return list<RoundShape>
     */
    private function shape(array $cells): array
    {
        $winnersRounds = 0;
        $lastRound = [];

        foreach ($cells as $cell) {
            if ($cell['bracket'] === DoubleEliminationGenerator::BRACKET_WINNERS) {
                $winnersRounds = max($winnersRounds, $cell['round']);
            }

            $display = RoundShape::displayBracket($cell['bracket']) ?? '';
            $lastRound[$display] = max($lastRound[$display] ?? 0, $cell['round']);
        }

        $rounds = [];

        foreach ($cells as $cell) {
            $key = RoundShape::keyFor($cell['bracket'], $cell['round']);
            $rounds[$key] ??= [
                'bracket' => RoundShape::displayBracket($cell['bracket']),
                'brackets' => [],
                'round' => $cell['round'],
                'matches' => 0,
            ];

            if (! in_array($cell['bracket'], $rounds[$key]['brackets'], true)) {
                $rounds[$key]['brackets'][] = $cell['bracket'];
            }

            if (! $cell['bye']) {
                $rounds[$key]['matches']++;
            }
        }

        $shapes = [];

        foreach ($rounds as $key => $round) {
            if ($round['matches'] === 0) {
                continue;
            }

            sort($round['brackets']);

            $shapes[] = new RoundShape(
                key: $key,
                bracket: $round['bracket'],
                brackets: $round['brackets'],
                round: $round['round'],
                wave: $this->wave($round['bracket'], $round['round'], $winnersRounds),
                matchCount: $round['matches'],
                distanceFromFinal: $round['bracket'] === DoubleEliminationGenerator::BRACKET_GRAND_FINAL
                    ? 0
                    : $lastRound[$round['bracket'] ?? ''] - $round['round'],
            );
        }

        usort($shapes, static fn (RoundShape $a, RoundShape $b): int => [$a->wave, $a->key] <=> [$b->wave, $b->key]);

        return $shapes;
    }

    /** Ruling 4 of the board plan: losers round r beside winners round r+1, the grand final after both. */
    private function wave(?string $bracket, int $round, int $winnersRounds): int
    {
        return match ($bracket) {
            DoubleEliminationGenerator::BRACKET_LOSERS => $round + 1,
            DoubleEliminationGenerator::BRACKET_GRAND_FINAL => $round + max(0, $winnersRounds - 1),
            default => $round,
        };
    }
}
