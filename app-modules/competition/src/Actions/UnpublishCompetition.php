<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Competition\Actions\Concerns\RecordsPlanning;
use Konventix\Competition\Actions\Concerns\TransitionsCompetitionStatus;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Events\CompetitionUnpublished;
use Konventix\Competition\Models\Competition;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Takes an announced competition back off the public pages:
 * `Published → Draft`, the unpublish arrow of design §4.
 *
 * `published_at` is cleared with it — it is the timestamp of *being*
 * published, and a draft carrying one would make every "is this public?"
 * read two fields and disagree with itself. A later publish stamps a fresh
 * one.
 *
 * Emits `CompetitionUnpublished` (0.9.1, #331; design §14 "Unpublishing a
 * competition tells nobody"), so a consumer that projected the competition on
 * `CompetitionPublished` can forget it. The dispatch is registered only after
 * `transition()` has succeeded: a refused unpublish throws before it and
 * announces nothing.
 *
 * Since #364 (final review, I1): `projected_ends_at_announced` is cleared
 * with the same reasoning as `signup_opened_at` — Agenda's row is gone too
 * (its own listener deletes it on this event), so the marker of what was
 * last told about an end that no longer has anywhere to land would
 * otherwise survive and block a republish's own fresh end from looking like
 * a change.
 */
final class UnpublishCompetition implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;
    use RecordsPlanning;
    use TransitionsCompetitionStatus;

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

    public function handle(Competition $competition): Competition
    {
        return DB::transaction(function () use ($competition): Competition {
            $competition = $this->transition(
                $competition,
                CompetitionStatus::Draft,
                // `signup_opened_at` too: a competition published again is
                // announced again when its window is open (`AnnounceSignupOpened`).
                ['published_at' => null, 'signup_opened_at' => null, 'projected_ends_at_announced' => null],
            );

            $this->recordPlanning('competition.unpublished', (string) $competition->getKey(), $competition->brand_id, ['name' => $competition->name]);

            DB::afterCommit(static function () use ($competition): void {
                event(new CompetitionUnpublished(
                    competitionId: $competition->id,
                    eventId: $competition->event_id,
                    brandId: $competition->brand_id,
                    unpublishedAt: now()->toIso8601String(),
                ));
            });

            return $competition;
        });
    }
}
