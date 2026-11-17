<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Competition\Actions\Concerns\GuardsCompetitionIdentity;
use Konventix\Competition\Actions\Concerns\ReadsArguments;
use Konventix\Competition\Actions\Concerns\RecordsPlanning;
use Konventix\Competition\Data\CompetitionData;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Events\CompetitionCreated;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Stage;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Creates a competition **and its first stage** from the console form
 * (design §7.1, §9). One Action because they are one thing to the organizer
 * and because the format only exists on the stage: a competition without a
 * stage has nowhere to keep the format the form just asked for.
 *
 * It always starts in `Draft` (§4). Publishing is a transition with its own
 * Action and its own event, not a checkbox on the create form.
 *
 * The brand comes from the request, not from context: the admin host
 * resolves none (ADR-0029), so `brand_id` is force-filled before the save
 * and `BelongsToBrand`'s creating hook finds it already set. The stage gets
 * the same treatment — a stage created inside an admin-host request would
 * otherwise have no brand to inherit.
 *
 * Emits `CompetitionCreated` after commit (competition sponsors and prizes design, R1).
 */
final class CreateCompetition implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;
    use GuardsCompetitionIdentity;
    use ReadsArguments;
    use RecordsPlanning;

    public function __construct(
        private readonly EnsureStagePlan $plans,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageCompetitions;
    }

    /**
     * The console row rule (ADR-0015 step 4, §5.1): the brand inside the
     * console scope with Competition on (`ChecksConsoleBrand`); a system
     * actor passes.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $brandId = $this->argument($arguments, 0, 'brandId');

        return is_string($brandId) && $this->mayActOnBrand($actor, $brandId);
    }

    public function handle(string $brandId, CompetitionData $data): Competition
    {
        return DB::transaction(function () use ($brandId, $data): Competition {
            $this->guardSlug($brandId, $data->eventId, $data->slug);
            $this->guardDiscipline($brandId, $data->disciplineId);
            $this->guardStageFormat($data);
            $this->guardDeadline($data);

            $competition = new Competition;
            $competition->forceFill([
                'brand_id' => $brandId,
                'event_id' => $data->eventId,
                'discipline_id' => $data->disciplineId,
                'name' => $data->name,
                'slug' => $data->slug,
                'status' => CompetitionStatus::Draft,
                'description' => $data->description,
                'rules' => $data->rules,
                'max_entrants' => $data->maxEntrants,
                'signup_opens_at' => $data->signupOpensAtInstant(),
                'signup_closes_at' => $data->signupClosesAtInstant(),
                'starts_at' => $data->startsAtInstant(),
                'must_finish_by' => $data->mustFinishByInstant(),
                'priority' => $data->priority,
                'check_in_mode' => $data->checkInMode,
                'check_in_opens_minutes_before' => $data->checkInOpensMinutesBefore,
                'requires_event_check_in' => $data->requiresEventCheckIn,
                'result_submission_mode' => $data->resultSubmissionMode,
                'proof_policy' => $data->proofPolicy,
                'game_server_results' => $data->gameServerResults,
                'game_server_confirm_minutes' => $data->gameServerConfirmMinutes,
                'published_at' => null,
            ])->save();

            $stage = new Stage;
            $stage->forceFill([
                'brand_id' => $brandId,
                'competition_id' => $competition->getKey(),
                'name' => $data->stageName,
                'format' => $data->stageFormat,
                'sequence' => 1,
                'settings' => $data->stageSettings,
            ])->save();

            $this->plans->handle($stage);

            $this->recordPlanning('competition.created', (string) $competition->getKey(), $brandId, ['event_id' => $competition->event_id, 'name' => $competition->name, 'slug' => $competition->slug]);

            // R1: read models of every competition learn the draft at once —
            // after commit, so a refused create announces nothing.
            DB::afterCommit(static function () use ($competition): void {
                event(new CompetitionCreated(
                    competitionId: $competition->id,
                    eventId: $competition->event_id,
                    disciplineId: $competition->discipline_id,
                    brandId: $competition->brand_id,
                    name: $competition->name,
                    slug: $competition->slug,
                    status: $competition->status->value,
                    at: now()->toIso8601String(),
                ));
            });

            return $competition;
        });
    }
}
