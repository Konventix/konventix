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
use Konventix\Competition\Events\SignupOpened;
use Konventix\Competition\Exceptions\IllegalCompetitionStateTransitionException;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\Stage;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Puts a competition back on signup: `SignupClosed → Published`, the reopen
 * arrow of design §4.
 *
 * `SignupOpened` is emitted because §4 says the organizer reopening is one
 * of its two causes. Whether anybody can actually enter still depends on the
 * window — a reopen over a window that has already passed announces the
 * intent and leaves `signupIsOpen()` false, which is why the console offers
 * the signup dates on the same screen.
 *
 * **Not over a drawn bracket.** A reopen takes the competition back to
 * `Published`, where signup can add entries the bracket would never draw, and
 * where "play" is still allowed (design §14, "where in the lifecycle the desk
 * may draw, empty and play": a draw is never made in `Published` for exactly
 * that reason). So it is refused while any stage is drawn, and the desk resets
 * the draw first (final review, part 1, I4).
 *
 * **Over a passed `signup_closes_at` the reopen does not last.** The
 * scheduler tick (`competition:signup-tick`, design §4) closes every
 * `Published` competition whose close date has passed, so it closes this one
 * again within a minute. The organizer moves the close date on the same
 * screen; that is what reopening over a passed window means.
 */
final class ReopenSignup implements AuthorizesRows, AuthorizingAction, DryRunSafe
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
            // Under the row lock the draw Actions take too, so a draw cannot
            // land between this check and the transition.
            Competition::withoutBrandScope()->whereKey($competition->getKey())->lockForUpdate()->firstOrFail();
            $competition->refresh();

            // Only a competition whose signup is closed is put back on
            // signup. The table also lets a draft reach `Published`, but that
            // arrow is `PublishCompetition`'s (it stamps `published_at` and
            // announces the page); the console picks the Action by state and
            // the token API's `:reopen-signup` must not be a way round it (#666).
            if ($competition->status !== CompetitionStatus::SignupClosed) {
                throw IllegalCompetitionStateTransitionException::forTransition($competition->id, $competition->status, CompetitionStatus::Published);
            }

            $drawn = Stage::withoutBrandScope()
                ->where('brand_id', $competition->brand_id)
                ->where('competition_id', $competition->getKey())
                ->whereNotNull('generated_at')
                ->exists();

            if ($drawn) {
                throw IllegalCompetitionStateTransitionException::drawnBracketBlocksReopen((string) $competition->getKey());
            }

            // Stamped like the tick's announcement (`AnnounceSignupOpened`),
            // because this emits the same event: the tick must not say it a
            // second time a minute later.
            $competition = $this->transition($competition, CompetitionStatus::Published, [
                'signup_opened_at' => now(),
            ]);

            $entrantCount = Entrant::countSlotHolders($competition->brand_id, $competition->id);

            $this->recordPlanning('competition.signup-reopened', (string) $competition->getKey(), $competition->brand_id, ['name' => $competition->name, 'entrants' => $entrantCount]);

            DB::afterCommit(static function () use ($competition, $entrantCount): void {
                event(new SignupOpened(
                    competitionId: $competition->id,
                    eventId: $competition->event_id,
                    brandId: $competition->brand_id,
                    entrantCount: $entrantCount,
                    at: now()->toIso8601String(),
                ));
            });

            return $competition;
        });
    }
}
