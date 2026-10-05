<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Competition\Board\Reconciliation\MatchFact;
use Konventix\Competition\Board\Reconciliation\ProjectedRound;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One round of a block (board design §7.4's per-round table). */
#[TypeScript]
final class BoardRoundData extends Data
{
    /**
     * @param  list<string|null>  $brackets
     */
    public function __construct(
        public readonly string $key,
        public readonly ?string $bracket,
        public readonly array $brackets,
        public readonly int $round,
        public readonly int $wave,
        public readonly int $matches,
        public readonly int $openMatches,
        public readonly int $callableMatches,
        public readonly float $expectedMaps,
        public readonly int $playMinutes,
        public readonly int $turnaround,
        public readonly int $reserve,
        public readonly bool $overridden,
        public readonly string $plannedStartsAt,
        public readonly string $plannedEndsAt,
        public readonly string $projectedStartsAt,
        public readonly string $projectedEndsAt,
        public readonly ?string $actualStartsAt,
        public readonly ?string $actualEndsAt,
        public readonly bool $finished,
        public readonly bool $current,
    ) {}

    /**
     * @param  list<MatchFact>  $facts
     */
    public static function ofRound(ProjectedRound $round, array $facts): self
    {
        $shape = $round->estimate->shape;
        $open = count(array_filter($facts, static fn (MatchFact $fact): bool => ! $fact->isBye && $fact->roundKey === $shape->key && $fact->isOpen()));
        $callable = count(array_filter($facts, static fn (MatchFact $fact): bool => ! $fact->isBye && $fact->roundKey === $shape->key && $fact->isCallable()));

        return new self(
            key: $shape->key,
            bracket: $shape->bracket,
            brackets: $shape->brackets,
            round: $shape->round,
            wave: $shape->wave,
            matches: $shape->matchCount,
            openMatches: $open,
            callableMatches: $callable,
            expectedMaps: $round->estimate->expectedMaps,
            playMinutes: $round->estimate->playMinutes,
            turnaround: $round->estimate->turnaround,
            reserve: $round->estimate->reserve,
            overridden: $round->estimate->overridden,
            plannedStartsAt: $round->estimate->plannedStartsAt->toIso8601String(),
            plannedEndsAt: $round->estimate->plannedEndsAt->toIso8601String(),
            projectedStartsAt: $round->projectedStartsAt->toIso8601String(),
            projectedEndsAt: $round->projectedEndsAt->toIso8601String(),
            actualStartsAt: $round->actualStartsAt?->toIso8601String(),
            actualEndsAt: $round->actualEndsAt?->toIso8601String(),
            finished: $round->finished,
            current: $round->current,
        );
    }
}
