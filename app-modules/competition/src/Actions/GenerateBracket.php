<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Competition\Actions\Concerns\GuardsCompetitionLifecycle;
use Konventix\Competition\Board\AnnounceProjectedEnd;
use Konventix\Competition\Board\Events\BoardInputChanged;
use Konventix\Competition\Brackets\FormatRegistry;
use Konventix\Competition\Brackets\Plan\BracketPlan;
use Konventix\Competition\Brackets\PlanWriter;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Enums\StageEntrySource;
use Konventix\Competition\Exceptions\StageDrawRefusedException;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Seeding\PreviousStageField;
use Konventix\Competition\Seeding\SignupField;
use Konventix\Competition\Seeding\StageCompletion;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Persists a stage's bracket from its format's plan (ADR-0019).
 *
 * The split is deliberate: generators are pure functions returning a plan,
 * and this is the only thing that writes. That keeps every correctness
 * property provable in memory (see `BracketMathematicsTest`), keeps the
 * transaction in one place, and means adding a format cannot introduce a new
 * way of touching the database.
 *
 * Refuses to run twice. Regenerating a bracket mid-tournament would orphan
 * results that already exist, so it is an explicit refusal rather than a
 * silent truncate — a destructive redraw should be a deliberate act with its
 * own Action, not a side effect of clicking generate again. That Action is
 * `RegenerateBracket` (design §7.5), and it is allowed until the first
 * recorded result.
 */
final class GenerateBracket implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;
    use GuardsCompetitionLifecycle;

    public function __construct(
        private readonly FormatRegistry $formats,
        private readonly PlanWriter $writer,
        private readonly SignupField $field,
        private readonly PreviousStageField $previousStageField,
        private readonly StageCompletion $completion,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageSchedule;
    }

    /**
     * The console row rule (ADR-0015 step 4, §5.1): every row's brand inside
     * the console scope with Competition on (`ChecksConsoleBrand`); a system
     * actor passes.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    public function handle(Stage $stage): BracketPlan
    {
        return DB::transaction(function () use ($stage): BracketPlan {
            // §4: drawn once signup is closed — never while signup may still
            // add somebody the bracket would leave out.
            $competition = $this->guardDrawIsOpen($stage->competition_id);

            if ($stage->isGenerated()) {
                throw new StageDrawRefusedException(sprintf(
                    'Stage [%s] was already generated at %s; regenerating would orphan recorded results.',
                    $stage->id,
                    $stage->generated_at?->toIso8601String() ?? 'unknown',
                ));
            }

            $generator = $this->formats->get($stage->format);

            // Seed order is the entrants' seeding, with unseeded entrants
            // falling in behind in a stable order — a bracket must be
            // reproducible from the same field. `SignupField` owns the two
            // rules that decide it (design §6, §7.5) so that this and the
            // seed sources that *order* the same field cannot disagree about
            // who is in it.
            $field = $stage->entry_source === StageEntrySource::PreviousStage
                ? $this->previousStageField($stage)
                : $this->field->entrantIds($stage);

            if ($stage->isGrandPrix() && count($field) < 2) {
                throw new StageDrawRefusedException(sprintf(
                    'Stage [%s] is a Grand Prix and needs at least two drivers; its field has %d.',
                    $stage->id,
                    count($field),
                ));
            }

            $plan = $generator->generate(
                $field,
                array_merge($generator->defaults(), $stage->settings ?? []),
            );

            $this->writer->write($stage, $plan);

            // The field the bracket was drawn from, kept whole: `start`
            // compares it with the field as it is then and refuses a drift
            // (final review, part 1, I4). The slots alone would not do — an
            // odd Swiss round one leaves its bye entrant out of every match.
            $stage->forceFill(['generated_at' => now(), 'drawn_entrant_ids' => $field])->save();

            DB::afterCommit(static function () use ($competition): void {
                event(new BoardInputChanged($competition->brand_id, $competition->event_id));
                app(AnnounceProjectedEnd::class)->handle($competition);
            });

            return $plan;
        });
    }

    /**
     * A later stage draws once the one before it is done (board design
     * §9.3): every match settled and standings computed, or the leaderboard
     * closed.
     *
     * @return list<string>
     */
    private function previousStageField(Stage $stage): array
    {
        $previous = $this->completion->previousOf($stage);

        if ($previous === null || ! $this->completion->isDone($previous)) {
            throw new StageDrawRefusedException(sprintf(
                'Stage [%s] takes its field from the previous stage, which is not done yet: every match settled and standings calculated, or the leaderboard closed.',
                $stage->id,
            ));
        }

        // A Grand Prix with a tie at the cut hands on nobody of the tied: the
        // organizers rule first (D-CMP-55), never the entrant id (#646).
        if ($previous->isGrandPrix() && $this->previousStageField->tiedAtTheCut($previous) !== []) {
            throw new StageDrawRefusedException(sprintf(
                'Stage [%s] takes its field from a Grand Prix with a tie at the cut; decide the tied drivers\' order first.',
                $stage->id,
            ));
        }

        return $this->previousStageField->entrantIds($stage);
    }
}
