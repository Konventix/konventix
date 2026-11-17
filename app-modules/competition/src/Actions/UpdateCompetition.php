<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Competition\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Competition\Actions\Concerns\GuardsCompetitionIdentity;
use Konventix\Competition\Actions\Concerns\LocksEntryTickets;
use Konventix\Competition\Actions\Concerns\RecordsPlanning;
use Konventix\Competition\Board\Events\BoardInputChanged;
use Konventix\Competition\Data\CompetitionData;
use Konventix\Competition\Data\GrandPrixSettings;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Events\CompetitionDetailsChanged;
use Konventix\Competition\Events\CompetitionRescheduled;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\Stage;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Edits a competition and its first stage (design §7.1, §9).
 *
 * Three things it will not do:
 *
 * - **Move an entered competition to another event.** Teams are per event
 *   (D-CMP-14), so the entrants would end up in a competition their teams do
 *   not belong to — `EnterCompetition` refuses that combination at signup and
 *   an edit must not create it behind its back.
 * - **Touch the lifecycle.** `status` moves through the lifecycle Actions
 *   only (§4).
 * - **Re-format a generated stage.** Once a bracket is drawn, its format is
 *   the shape of the matches that exist; changing the string would leave the
 *   rows behind. `GenerateBracket` refuses a second generation for the same
 *   reason, and a redraw is a deliberate act with its own Action.
 *
 * `starts_at` moving is a fact other modules hold: Agenda's programme
 * renders the block at that time (timetable design §4). It emits
 * `CompetitionRescheduled` — but not for a draft, because nothing outside
 * this module has heard of a draft competition yet. Name, slug and event
 * moving emit `CompetitionDetailsChanged` (#332) — for a draft too since 0.23.4,
 * because Sponsoring keeps a copy of every competition (R1).
 */
final class UpdateCompetition implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;
    use GuardsCompetitionIdentity;
    use LocksEntryTickets;
    use RecordsPlanning;

    public function __construct(
        private readonly EnsureStagePlan $plans,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageCompetitions;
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

    public function handle(Competition $competition, CompetitionData $data): Competition
    {
        return DB::transaction(function () use ($competition, $data): Competition {
            $this->guardSlug($competition->brand_id, $data->eventId, $data->slug, exceptId: (string) $competition->getKey());
            $this->guardDiscipline($competition->brand_id, $data->disciplineId);
            $this->guardStageFormat($data);
            $this->guardDeadline($data);
            $this->guardFrozenEvent($competition, $data);

            $previousStartsAt = $competition->starts_at?->toIso8601String();
            $previousName = $competition->name;
            $previousSlug = $competition->slug;
            $previousEventId = $competition->event_id;
            $startsAt = $data->startsAtInstant();
            $previousMustFinishBy = $competition->getOriginal('must_finish_by');

            $competition->forceFill([
                'event_id' => $data->eventId,
                'discipline_id' => $data->disciplineId,
                'name' => $data->name,
                'slug' => $data->slug,
                'description' => $data->description,
                'rules' => $data->rules,
                'max_entrants' => $data->maxEntrants,
                'signup_opens_at' => $data->signupOpensAtInstant(),
                'signup_closes_at' => $data->signupClosesAtInstant(),
                'starts_at' => $startsAt,
                'must_finish_by' => $data->mustFinishByInstant(),
                'priority' => $data->priority,
                'check_in_mode' => $data->checkInMode,
                'check_in_opens_minutes_before' => $data->checkInOpensMinutesBefore,
                'requires_event_check_in' => $data->requiresEventCheckIn,
                'result_submission_mode' => $data->resultSubmissionMode,
                'proof_policy' => $data->proofPolicy,
                'game_server_results' => $data->gameServerResults,
                'game_server_confirm_minutes' => $data->gameServerConfirmMinutes,
            ])->save();

            $this->syncFirstStage($competition, $data);

            $this->recordPlanning('competition.updated', (string) $competition->getKey(), $competition->brand_id, ['event_id' => $competition->event_id, 'name' => $competition->name, 'slug' => $competition->slug]);

            $moved = $previousStartsAt !== $startsAt?->toIso8601String();
            $announced = $competition->status !== CompetitionStatus::Draft;

            if ($moved && $announced) {
                DB::afterCommit(static function () use ($competition, $previousStartsAt, $startsAt): void {
                    event(new CompetitionRescheduled(
                        competitionId: $competition->id,
                        eventId: $competition->event_id,
                        brandId: $competition->brand_id,
                        previousStartsAt: $previousStartsAt,
                        startsAt: $startsAt?->toIso8601String(),
                        at: now()->toIso8601String(),
                    ));
                });
            }

            // Name, slug and event are facts other modules hold (#332): the
            // programme's block, and since 0.23.4 Sponsoring's copy of every
            // competition, drafts included (competition sponsors and prizes
            // design, R1). Told after commit, once per save. Agenda updates
            // only rows it already has, so a draft's rename changes nothing
            // there.
            $renamed = $previousName !== $competition->name
                || $previousSlug !== $competition->slug
                || $previousEventId !== $competition->event_id;

            if ($renamed) {
                DB::afterCommit(static function () use ($competition, $previousEventId, $startsAt): void {
                    event(new CompetitionDetailsChanged(
                        competitionId: $competition->id,
                        brandId: $competition->brand_id,
                        eventId: $competition->event_id,
                        previousEventId: $previousEventId !== $competition->event_id ? $previousEventId : null,
                        name: $competition->name,
                        slug: $competition->slug,
                        status: $competition->status->value,
                        startsAt: $startsAt?->toIso8601String(),
                        at: now()->toIso8601String(),
                    ));
                });
            }

            // ADR-0085 point 7: the ticket locks carry the name as their
            // label ("die Anmeldung zu „…“"), stored by Admission; asking for
            // each lock again refreshes the wording.
            if ($previousName !== $competition->name) {
                $this->refreshEntryTicketLabels($competition);
            }

            // `BoardProjection` reads `must_finish_by` as the deadline it
            // measures slack against: a change to it needs no contract
            // event, only the board's own ping. The same goes for the row's
            // priority (its order, #790) and signup window (shown, #789).
            $mustFinishByChanged = $previousMustFinishBy?->toIso8601String() !== $competition->must_finish_by?->toIso8601String();
            $boardRowChanged = $competition->wasChanged(['priority', 'signup_opens_at', 'signup_closes_at']);

            if ($mustFinishByChanged || $boardRowChanged) {
                DB::afterCommit(static function () use ($competition): void {
                    event(new BoardInputChanged($competition->brand_id, $competition->event_id));
                });
            }

            return $competition;
        });
    }

    /**
     * The first stage carries the format (§7.1). A competition created
     * before this slice may have none; the form still edits one, so it is
     * created rather than refused.
     */
    private function syncFirstStage(Competition $competition, CompetitionData $data): void
    {
        $stage = Stage::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->where('competition_id', $competition->getKey())
            ->orderBy('sequence')
            ->first();

        if ($stage === null) {
            $stage = new Stage;
            $stage->forceFill([
                'brand_id' => $competition->brand_id,
                'competition_id' => $competition->getKey(),
                'name' => $data->stageName,
                'format' => $data->stageFormat,
                'sequence' => 1,
                'settings' => $data->stageSettings,
            ])->save();

            $this->plans->handle($stage);

            return;
        }

        if ($stage->isGenerated() && ($stage->format !== $data->stageFormat)) {
            throw ValidationException::withMessages([
                'stageFormat' => __('This bracket is already drawn; its format cannot change.'),
            ]);
        }

        $this->guardGrandPrixShape($stage, $data);
        $this->guardDrawnSettings($stage, $data);

        $formatChanged = $stage->format !== $data->stageFormat;
        $plan = $this->plans->handle($stage);
        $planUnedited = EnsureStagePlan::isUnedited($stage, $plan);

        $stage->forceFill([
            'name' => $data->stageName,
            'format' => $data->stageFormat,
            'settings' => $data->stageSettings,
        ])->save();

        // A new points table or advancement rule changes the table that exists.
        if ($stage->isGrandPrix() && $stage->isGenerated()) {
            app(CalculateStandings::class)->handle($stage);
        }

        if ($formatChanged && $planUnedited) {
            EnsureStagePlan::resetToDefaults($stage, $plan);
        }
    }

    /**
     * Once a Grand Prix stage is drawn its lobbies exist: the settings that
     * shaped them (lobby size, races, unit, mode, draw) are frozen. The points
     * table and who advances stay editable — the table is recomputed.
     */
    private function guardGrandPrixShape(Stage $stage, CompetitionData $data): void
    {
        if (! $stage->isGrandPrix() || ! $stage->isGenerated() || $data->stageFormat !== $stage->format) {
            return;
        }

        $before = $stage->grandPrixSettings()->toStageSettings();
        $after = GrandPrixSettings::ofStageSettings($data->stageSettings)->toStageSettings();

        foreach (['lobby_size', 'races', 'result_unit', 'lobby_mode', 'lobby_draw'] as $key) {
            if ($before[$key] !== $after[$key]) {
                throw ValidationException::withMessages([
                    'stageSettings.'.$key => __('The lobbies are drawn; this setting is frozen.'),
                ]);
            }
        }
    }

    /**
     * Once the first stage is drawn, its best-of, Swiss rounds and group
     * shape are frozen, as a later stage's are once it has started
     * (`UpdateStage`, #774): the bracket and its matches were made under them.
     */
    private function guardDrawnSettings(Stage $stage, CompetitionData $data): void
    {
        if (! $stage->isGenerated() || $data->stageFormat !== $stage->format) {
            return;
        }

        foreach (['best_of', 'total_rounds', 'group_size', 'group_count'] as $key) {
            $before = $stage->settings[$key] ?? null;
            $after = $data->stageSettings[$key] ?? null;

            if (($before === null ? null : (int) $before) !== ($after === null ? null : (int) $after)) {
                throw ValidationException::withMessages([
                    'stageSettings.'.$key => __('The bracket is drawn; this setting is frozen.'),
                ]);
            }
        }
    }

    private function guardFrozenEvent(Competition $competition, CompetitionData $data): void
    {
        if ($competition->event_id === $data->eventId) {
            return;
        }

        $entered = Entrant::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->where('competition_id', $competition->getKey())
            ->exists();

        if ($entered) {
            throw ValidationException::withMessages([
                'eventId' => __('Teams have already entered; this competition stays with its event.'),
            ]);
        }
    }
}
