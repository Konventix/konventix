<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Competition\Actions\Concerns\GuardsPauseWrites;
use Konventix\Competition\Actions\Concerns\RecordsPlanning;
use Konventix\Competition\Board\AnnounceProjectedEnd;
use Konventix\Competition\Board\Events\BoardInputChanged;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Models\CompetitionPause;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/** Deletes a hand-entered pause; an Agenda-sourced one is refused (board design §7.3). */
final class DeletePause implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;
    use GuardsPauseWrites;
    use RecordsPlanning;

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

    public function handle(CompetitionPause $pause): void
    {
        DB::transaction(function () use ($pause): void {
            $this->guardHandEntered($pause);
            $this->guardEventStillOn($pause->brand_id, $pause->event_id);

            $brandId = $pause->brand_id;
            $eventId = $pause->event_id;

            $pause->delete();

            $this->recordPlanning('competition.pause-deleted', (string) $pause->getKey(), $brandId, ['event_id' => $eventId, 'label' => $pause->label]);

            DB::afterCommit(static function () use ($brandId, $eventId): void {
                event(new BoardInputChanged($brandId, $eventId));
                app(AnnounceProjectedEnd::class)->forEvent($brandId, $eventId);
            });
        });
    }
}
