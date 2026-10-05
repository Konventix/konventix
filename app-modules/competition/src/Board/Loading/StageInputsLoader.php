<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Loading;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Konventix\Competition\Actions\EnsureStagePlan;
use Konventix\Competition\Board\Estimation\EntrantCountLadder;
use Konventix\Competition\Board\Estimation\RoundShape;
use Konventix\Competition\Board\Estimation\RoundShapeReader;
use Konventix\Competition\Board\Estimation\StagePlanInput;
use Konventix\Competition\Board\Reconciliation\MatchFact;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\StageFormat;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\MatchServer;
use Konventix\Competition\Models\MatchSlot;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Models\StagePlan;
use Konventix\Competition\Seeding\SignupField;

/**
 * Reads the stages, plans, matches and slots of a set of competitions in a
 * handful of queries and turns them into `StageInputs` (board design §5).
 * Escapes `BrandScope` on every read: the board runs on the admin host and
 * in the scheduler. A stage without a plan row reads the defaults; a read
 * never writes.
 *
 * Ruling P4: a later stage's entrant count falls back on the previous
 * stage's `advance_count` when it is set, else the previous stage's own
 * *resolved* entrant count — the whole field advances when nobody set an
 * advance count — never a flat eight.
 */
final class StageInputsLoader
{
    public function __construct(
        private readonly RoundShapeReader $shapes,
        private readonly SignupField $signupField,
    ) {}

    /**
     * @param  iterable<Competition>  $competitions
     * @return array<string, list<StageInputs>>
     */
    public function forCompetitions(iterable $competitions): array
    {
        /** @var Collection<string, Competition> $byId */
        $byId = collect($competitions)->keyBy(fn (Competition $competition): string => (string) $competition->getKey());

        if ($byId->isEmpty()) {
            return [];
        }

        $ids = $byId->keys()->all();
        $brandIds = $byId->map(fn (Competition $competition): string => (string) $competition->brand_id)->unique()->values()->all();

        $stages = Stage::withoutBrandScope()->whereIn('brand_id', $brandIds)->whereIn('competition_id', $ids)->orderBy('sequence')->get();
        $stageIds = $stages->pluck('id')->all();
        $plans = StagePlan::withoutBrandScope()->whereIn('brand_id', $brandIds)->whereIn('stage_id', $stageIds)->get()->keyBy('stage_id');
        $matches = CompetitionMatch::withoutBrandScope()->whereIn('brand_id', $brandIds)->whereIn('stage_id', $stageIds)->get()->groupBy('stage_id');
        $slots = collect(MatchSlot::withoutBrandScope()
            ->whereIn('brand_id', $brandIds)
            ->whereIn('competition_match_id', $matches->flatten()->pluck('id')->all())
            ->get()
            ->groupBy('competition_match_id')
            ->map(self::asSupportCollection(...))
            ->all());
        $sessionStates = MatchServer::withoutBrandScope()
            ->whereIn('brand_id', $brandIds)
            ->whereIn('match_id', $matches->flatten()->pluck('id')->all())
            ->pluck('session_state', 'match_id');
        $registered = Entrant::withoutBrandScope()
            ->selectRaw('competition_id, count(*) as aggregate')
            ->whereIn('brand_id', $brandIds)
            ->whereIn('competition_id', $ids)
            ->whereIn('state', Entrant::slotHoldingStates())
            ->groupBy('competition_id')
            ->pluck('aggregate', 'competition_id');

        $result = [];

        foreach ($stages->groupBy('competition_id') as $competitionId => $competitionStages) {
            $competition = $byId->get((string) $competitionId);

            if ($competition === null) {
                continue;
            }

            $previous = null;

            foreach ($competitionStages->values() as $index => $stage) {
                $inputs = $this->inputsFor(
                    $competition,
                    $stage,
                    $index === 0,
                    $previous,
                    $plans->get($stage->id),
                    $matches->get($stage->id) ?? collect(),
                    $slots,
                    $sessionStates,
                    (int) ($registered[$competitionId] ?? 0),
                );

                $result[(string) $competitionId][] = $inputs;
                $previous = $inputs;
            }
        }

        return $result;
    }

    /**
     * @param  Collection<int, CompetitionMatch>  $matches
     * @param  Collection<string, Collection<int, MatchSlot>>  $slots
     * @param  Collection<string, string|null>  $sessionStates  match ULID => GameOps session state
     */
    private function inputsFor(
        Competition $competition,
        Stage $stage,
        bool $isFirst,
        ?StageInputs $previous,
        ?StagePlan $plan,
        Collection $matches,
        Collection $slots,
        Collection $sessionStates,
        int $registered,
    ): StageInputs {
        $format = $stage->stageFormat() ?? StageFormat::SingleElimination;
        $settings = $stage->settings ?? [];
        $planInput = StagePlanInput::ofPlan($plan ?? new StagePlan(EnsureStagePlan::defaultsFor($stage)));

        $firstRound = [];

        foreach ($matches as $match) {
            $bracket = $match->bracket ?? '';
            $firstRound[$bracket] = min($firstRound[$bracket] ?? PHP_INT_MAX, $match->round);
        }

        $facts = [];
        $cells = [];

        foreach ($matches as $match) {
            $matchSlots = $slots->get($match->id) ?? collect();
            $entrantIds = array_values(array_map(strval(...), $matchSlots->pluck('entrant_id')->filter()->all()));
            // The "one side known in the first round" bye rule does not hold
            // for a losers bracket: its round one is waiting for a drop-in
            // from winners round one, still being played, so a single known
            // side there is a real match in progress, not a bye (final
            // review, M1).
            $isBye = count($entrantIds) === 1
                && $match->round === $firstRound[$match->bracket ?? '']
                && ($match->bracket ?? '') !== 'losers';

            $cells[] = ['bracket' => $match->bracket, 'round' => $match->round, 'bye' => $isBye];
            $facts[] = new MatchFact(
                matchId: $match->id,
                roundKey: RoundShape::keyFor($match->bracket, $match->round),
                state: $match->state,
                isBye: $isBye,
                startedAt: self::immutable($match->started_at),
                scheduledAt: self::immutable($match->scheduled_at),
                finishedAt: self::immutable($match->finished_at),
                scoreSum: (int) $matchSlots->sum('score'),
                entrantIds: $entrantIds,
                sessionState: $sessionStates->get($match->id),
            );
        }

        $drawn = $stage->isGenerated() && ! $stage->isLeaderboard() ? count($stage->drawn_entrant_ids ?? []) : null;
        $signupClosed = in_array($competition->status, [
            CompetitionStatus::SignupClosed, CompetitionStatus::Running, CompetitionStatus::Finished,
        ], true);

        $entrantCount = EntrantCountLadder::resolve(
            drawn: $drawn,
            override: $planInput->entrantCountOverride,
            isFirstStage: $isFirst,
            signupClosed: $signupClosed,
            ready: $isFirst && $signupClosed && $drawn === null ? count($this->signupField->entrantIds($stage)) : 0,
            maxEntrants: $competition->max_entrants,
            registered: $registered,
            previousAdvanceCount: $previous?->stage->advance_count ?? $previous?->entrantCount,
        );

        $shapes = $drawn !== null && $matches->isNotEmpty()
            ? $this->shapes->drawn($format, $settings, $drawn, $cells)
            : $this->shapes->planned($format, $settings, $entrantCount);

        return new StageInputs(
            stage: $stage,
            plan: $planInput,
            format: $format,
            bestOf: (int) ($settings['best_of'] ?? 1),
            shapes: $shapes,
            facts: $facts,
            entrantCount: $entrantCount,
        );
    }

    private static function immutable(?CarbonInterface $value): ?CarbonImmutable
    {
        return $value === null ? null : CarbonImmutable::instance($value);
    }

    /**
     * `groupBy()` preserves the query result's `Eloquent\Collection` class at
     * every level, which `Support\Collection`'s invariant generics then
     * refuse where `inputsFor()` types `$slots` as `Collection<string,
     * Collection<int, MatchSlot>>`; converting each group makes the runtime
     * type match the declared one exactly.
     *
     * @param  EloquentCollection<int, MatchSlot>  $group
     * @return Collection<int, MatchSlot>
     */
    private static function asSupportCollection(EloquentCollection $group): Collection
    {
        return collect($group->all());
    }
}
