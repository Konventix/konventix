<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Competition\Actions\Concerns\GuardsPauseWrites;
use Konventix\Competition\Actions\Concerns\ReadsArguments;
use Konventix\Competition\Actions\Concerns\RecordsPlanning;
use Konventix\Competition\Board\AnnounceProjectedEnd;
use Konventix\Competition\Board\Events\BoardInputChanged;
use Konventix\Competition\Data\PauseData;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Models\CompetitionPause;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/** Enters a pause on the board by hand (board design §4.2, §7.3). `ManageSchedule`. */
final class CreatePause implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;
    use GuardsPauseWrites;
    use ReadsArguments;
    use RecordsPlanning;

    public static function capability(): BackedEnum
    {
        return Permission::ManageSchedule;
    }

    /**
     * The console row rule (ADR-0015 step 4, §5.1): the pause's brand inside
     * the console scope with Competition on (`ChecksConsoleBrand`); a system
     * actor passes.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $brandId = $this->argument($arguments, 0, 'brandId');

        return is_string($brandId) && $this->mayActOnBrand($actor, $brandId);
    }

    public function handle(string $brandId, string $eventId, PauseData $data): CompetitionPause
    {
        return DB::transaction(function () use ($brandId, $eventId, $data): CompetitionPause {
            $this->guardEventStillOn($brandId, $eventId);

            $pause = new CompetitionPause([
                'event_id' => $eventId,
                'label' => $data->label,
                'starts_at' => $data->startsAtInstant(),
                'ends_at' => $data->endsAtInstant(),
                'kind' => $data->kind,
                'slow_factor' => $data->factor(),
            ]);
            $pause->forceFill(['brand_id' => $brandId])->save();

            $this->recordPlanning('competition.pause-created', (string) $pause->getKey(), $brandId, ['event_id' => $eventId, 'label' => $data->label]);

            DB::afterCommit(static function () use ($brandId, $eventId): void {
                event(new BoardInputChanged($brandId, $eventId));
                app(AnnounceProjectedEnd::class)->forEvent($brandId, $eventId);
            });

            return $pause;
        });
    }
}
