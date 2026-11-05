<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Competition\Actions\Concerns\RecordsPlanning;
use Konventix\Competition\Actions\Concerns\TransitionsCompetitionStatus;
use Konventix\Competition\Board\AnnounceProjectedEnd;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Events\CompetitionPublished;
use Konventix\Competition\Events\SignupOpened;
use Konventix\Competition\Exceptions\IllegalCompetitionStateTransitionException;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Entrant;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Announces a competition: `Draft → Published` (D-CMP-15, design §4).
 *
 * Signup is *derived* from here on — the window decides, not the state — so
 * publishing into a window that already contains now is the moment signup
 * opens, and `SignupOpened` says so. Publishing ahead of the window emits
 * nothing further; the scheduler tick that reaches the window does.
 *
 * `published_at` is set here rather than being the state: it is the
 * timestamp of this transition, which is all it ever meant.
 *
 * Since #364 (final review, I1): a stage or plan edited before this
 * announces nothing (`AnnounceProjectedEnd` refuses a draft), and Agenda's
 * own row does not exist until `CompetitionPublished` has been handled — so
 * publishing an already-scheduled competition is the first moment a
 * projected end can reach Agenda, and this is where that call goes, after
 * the event that creates the row it lands on.
 */
final class PublishCompetition implements AuthorizesRows, AuthorizingAction, DryRunSafe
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
            // Only a draft is announced. The table also lets `SignupClosed`
            // reach `Published`, but that arrow is `ReopenSignup`'s, which
            // asks about the drawn bracket first and emits `SignupOpened`;
            // the console picks it by state, and the token API's `:publish`
            // must not be a way round it (#666).
            Competition::withoutBrandScope()->whereKey($competition->getKey())->lockForUpdate()->firstOrFail();
            $competition->refresh();

            if ($competition->status !== CompetitionStatus::Draft) {
                throw IllegalCompetitionStateTransitionException::forTransition($competition->id, $competition->status, CompetitionStatus::Published);
            }

            $competition = $this->transition($competition, CompetitionStatus::Published, [
                'published_at' => $competition->published_at ?? now(),
            ]);

            $signupIsOpen = $competition->signupIsOpen();

            // Stamped when this announces the open window, so the tick
            // (`AnnounceSignupOpened`) does not say it again a minute later.
            if ($signupIsOpen) {
                $competition->forceFill(['signup_opened_at' => now()])->save();
            }
            $entrantCount = Entrant::countSlotHolders($competition->brand_id, $competition->id);

            $this->recordPlanning('competition.published', (string) $competition->getKey(), $competition->brand_id, ['name' => $competition->name, 'signup_open' => $signupIsOpen]);

            DB::afterCommit(static function () use ($competition, $signupIsOpen, $entrantCount): void {
                event(new CompetitionPublished(
                    competitionId: $competition->id,
                    eventId: $competition->event_id,
                    disciplineId: $competition->discipline_id,
                    brandId: $competition->brand_id,
                    name: $competition->name,
                    slug: $competition->slug,
                    status: $competition->status->value,
                    startsAt: $competition->starts_at?->toIso8601String(),
                    at: now()->toIso8601String(),
                ));

                // I1 (final review): Agenda's row now exists — the handler
                // of the event just dispatched creates it — so a first
                // publish is the moment the projected end reaches Agenda
                // too, rather than waiting for a later plan, pause or start
                // move to happen to announce it.
                app(AnnounceProjectedEnd::class)->handle($competition);

                if ($signupIsOpen) {
                    event(new SignupOpened(
                        competitionId: $competition->id,
                        eventId: $competition->event_id,
                        brandId: $competition->brand_id,
                        entrantCount: $entrantCount,
                        at: now()->toIso8601String(),
                    ));
                }
            });

            return $competition;
        });
    }
}
