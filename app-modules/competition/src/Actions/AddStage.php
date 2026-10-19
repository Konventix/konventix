<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Competition\Actions\Concerns\GuardsCompetitionLifecycle;
use Konventix\Competition\Board\AnnounceProjectedEnd;
use Konventix\Competition\Board\Events\BoardInputChanged;
use Konventix\Competition\Data\StageData;
use Konventix\Competition\Enums\StageEntrySource;
use Konventix\Competition\Exceptions\CompetitionLifecycleException;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Stage;

/**
 * Adds a stage behind the competition's last one (board design §9.3,
 * D-CMP-34): a group stage into playoffs, a qualifier into a final.
 *
 * A `previous_stage` stage needs a stage before it, and the number that
 * advances is written onto **that** stage (`advance_count` is "how many the
 * next stage takes from this one"). A `signup` stage behind another is
 * allowed: a second, separate bracket of the same signup.
 */
final class AddStage
{
    use GuardsCompetitionLifecycle;

    public function __construct(
        private readonly EnsureStagePlan $plans,
    ) {}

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

                $previous->forceFill(['advance_count' => $data->advanceCount])->save();
            }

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

            DB::afterCommit(static function () use ($locked): void {
                event(new BoardInputChanged($locked->brand_id, $locked->event_id));
                app(AnnounceProjectedEnd::class)->handle($locked);
            });

            return $stage;
        });
    }
}
