<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Competition\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Competition\Actions\Concerns\GuardsCompetitionIdentity;
use Konventix\Competition\Actions\Concerns\GuardsCompetitionLifecycle;
use Konventix\Competition\Actions\Concerns\RecordsPlanning;
use Konventix\Competition\Board\AnnounceProjectedEnd;
use Konventix\Competition\Board\Events\BoardInputChanged;
use Konventix\Competition\Data\StageData;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Enums\StageEntrySource;
use Konventix\Competition\Exceptions\CompetitionLifecycleException;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Seeding\SignupField;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Adds a stage behind the competition's last one (board design §9.3,
 * D-CMP-34): a group stage into playoffs, a qualifier into a final.
 *
 * A `previous_stage` stage needs a stage before it, and the number that
 * advances is written onto **that** stage (`advance_count` is "how many the
 * next stage takes from this one"). A `signup` stage behind another is
 * allowed: a second, separate bracket of the same signup.
 */
final class AddStage implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;
    use GuardsCompetitionIdentity;
    use GuardsCompetitionLifecycle;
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

    /**
     * How many drivers a stage holds or will hold: the field it was drawn
     * from, else what the stage before hands on, else everybody who can race.
     */
    private function fieldOf(Stage $stage): int
    {
        if ($stage->isGenerated()) {
            return count($stage->drawn_entrant_ids ?? []);
        }

        /** @var Stage|null $before */
        $before = $stage->entry_source === StageEntrySource::PreviousStage
            ? Stage::withoutBrandScope()
                ->where('brand_id', $stage->brand_id)
                ->where('competition_id', $stage->competition_id)
                ->where('sequence', '<', $stage->sequence)
                ->orderByDesc('sequence')
                ->first()
            : null;

        $handedOn = $before instanceof Stage ? $before->advance_count : null;

        return $handedOn ?? count(app(SignupField::class)->entrantIds($stage));
    }

    public function handle(Competition $competition, StageData $data): Stage
    {
        return DB::transaction(function () use ($competition, $data): Stage {
            $locked = $this->lockedCompetition($competition->id);

            if ($locked->status->isTerminal()) {
                throw CompetitionLifecycleException::over($locked->id, $locked->status);
            }

            /** @var Stage|null $previous */
            $previous = Stage::withoutBrandScope()
                ->where('brand_id', $locked->brand_id)
                ->where('competition_id', $locked->id)
                ->orderByDesc('sequence')
                ->lockForUpdate()
                ->first();

            if ($data->entrySource === StageEntrySource::PreviousStage) {
                if ($previous === null) {
                    throw ValidationException::withMessages([
                        'entrySource' => __('The first stage takes its field from signup.'),
                    ]);
                }

                // A Grand Prix hands on k per lobby plus its fill-ups
                // (D-CMP-55); `advance_count` mirrors that for the board's
                // field estimate, from the field it holds or will hold.
                $advance = $data->advanceCount;

                if ($previous->isGrandPrix() && $previous->grandPrixSettings()->advancePerLobby + $previous->grandPrixSettings()->advanceFill > 0) {
                    $field = $this->fieldOf($previous);
                    $advance = $field > 0 ? $previous->grandPrixSettings()->advanceCount($field) : $advance;
                }

                $previous->forceFill(['advance_count' => $advance])->save();
            }

            $this->guardGrandPrixSettings($data->format, $data->settings, 'settings');

            $stage = new Stage;
            $stage->forceFill([
                'brand_id' => $locked->brand_id,
                'competition_id' => $locked->id,
                'name' => $data->name,
                'format' => $data->format,
                'sequence' => ($previous->sequence ?? 0) + 1,
                'entry_source' => $data->entrySource,
                'advance_count' => null,
                'settings' => $data->settings,
            ])->save();

            $this->plans->handle($stage);

            $this->recordPlanning('competition.stage-added', (string) $stage->getKey(), $locked->brand_id, ['competition_id' => $locked->id, 'name' => $data->name, 'format' => $data->format]);

            DB::afterCommit(static function () use ($locked): void {
                event(new BoardInputChanged($locked->brand_id, $locked->event_id));
                app(AnnounceProjectedEnd::class)->handle($locked);
            });

            return $stage;
        });
    }
}
