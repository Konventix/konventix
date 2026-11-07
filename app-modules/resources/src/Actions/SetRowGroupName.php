<?php

declare(strict_types=1);

namespace Konventix\Resources\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Resources\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Events\ResourcesActionRecorded;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Support\ClosedEventSeats;
use Konventix\Resources\Support\SeatRace;

/**
 * Names the group a row ticket's row belongs to (ADR-0090, D-RES-14): the clan
 * or team the buyer shows on the seat plan. Plain text, trimmed, 1 to
 * {@see MAX_LENGTH} characters, no control characters, line breaks, format
 * characters (the bidirectional overrides and zero-width joiners that let a
 * name read as another) or line and paragraph separators; an empty value
 * clears it. **No word filter** — the length and the organisers' moderation
 * are the control (the chat has none either; a filter shared by both is a
 * later follow-up).
 *
 * Who: the claim's registrant, **until the event starts** (the event window's
 * start — after it only the organisers change it) **and while it is not closed**
 * (concluded, archived or cancelled: D-RES-15, ADR-0092), or an organiser with
 * `resources.book-on-behalf` at any time, to change or to clear a name they
 * find unfit. The same authority as a seat pick (`AssignPlacesToRegistration`,
 * R16): a system actor passes, a person must be the one the change is
 * attributed to, and an organiser must be inside their console scope.
 *
 * The name is public under the event's seat-names switch (ADR-0089), so a
 * change drops the event's cached public answers after the commit
 * (`seating:{event}`): the next read shows it, or no longer shows it.
 * Nothing else reacts — no event, no mail: the name is a label on the seat
 * plan, not a fact other modules need.
 *
 * ADR-0015 R16: the claim row is locked so two edits serialise, and the row is
 * only ever a row ticket's (`row_seats_min`) — a single ticket has no group.
 */
final class SetRowGroupName implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;

    public const int MAX_LENGTH = 40;

    public const string ACTOR_REGISTRANT = SeatRace::ACTOR_REGISTRANT;

    public const string ACTOR_OPERATOR = SeatRace::ACTOR_OPERATOR;

    public static function capability(): BackedEnum
    {
        return Capability::AuthenticatedOrToken;
    }

    /**
     * A system actor passes. A person must be the one the change is attributed
     * to (`$actorUserId` is their own id) and either the claim's registrant
     * (`registrant`) or hold `resources.book-on-behalf` on a brand of their
     * console scope (`operator`). Whether the event has started is the
     * registrant's rule in `handle()`, where the lock makes it exact.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $claim = $arguments[0] ?? $arguments['claim'] ?? null;
        $actorType = $arguments[2] ?? $arguments['actorType'] ?? null;
        $actorUserId = $arguments[3] ?? $arguments['actorUserId'] ?? null;

        if (! $claim instanceof ResourceClaim) {
            return false;
        }

        if ($actor->type === ActorType::System) {
            return true;
        }

        // An API token acts as an organiser only (D-RES-12): it is no registrant and has no
        // user id to be attributed to. The brand is the token's own, fixed by `ResolveApiBrand`.
        if ($actor->type === ActorType::ApiToken) {
            return $actorType === self::ACTOR_OPERATOR && $actorUserId === null && $actor->can(Permission::BookOnBehalf);
        }

        if ($actorUserId !== $actor->id) {
            return false;
        }

        return match ($actorType) {
            self::ACTOR_REGISTRANT => $claim->registrant_user_id === $actor->id,
            self::ACTOR_OPERATOR => $actor->can(Permission::BookOnBehalf) && $this->mayActOnRows($actor, $claim),
            default => false,
        };
    }

    /**
     * @param  string|null  $name  null, empty or blank clears the name
     *
     * @throws ValidationException keyed `groupName`
     */
    public function handle(ResourceClaim $claim, ?string $name, string $actorType, ?string $actorUserId): ResourceClaim
    {
        $value = $this->normalised($name);

        return DB::transaction(function () use ($claim, $value, $actorType): ResourceClaim {
            $locked = ResourceClaim::withoutBrandScope()
                ->whereKey($claim->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $locked->isRowClaim()) {
                throw $this->refuse(__('Only a row ticket has a group name.'));
            }

            if ($locked->state === ClaimState::Released) {
                throw $this->refuse(__('This registration no longer holds a seat claim.'));
            }

            if ($actorType === self::ACTOR_REGISTRANT) {
                // A closed event (D-RES-15, ADR-0092) is over whatever its start
                // says — a cancelled or concluded one may never have started.
                if (ClosedEventSeats::isClosed($locked->brand_id, $locked->event_id)) {
                    throw $this->refuse(__('This event is over, so the group name can no longer change.'));
                }

                if ($this->hasStarted($locked)) {
                    throw $this->refuse(__('The event has started: only the organisers can change the group name now.'));
                }
            }

            if ($locked->group_name !== $value) {
                $locked->forceFill(['group_name' => $value])->save();

                // The public plan prints it under the event's seat-names
                // switch: replace the cached answers once this has committed.
                app(BrandCache::class)->bumpScopeAfterCommit($locked->brand_id, 'seating:'.$locked->event_id);

                // The organiser's edit is audited, the text is not: it is the buyer's own.
                if ($actorType === self::ACTOR_OPERATOR) {
                    ResourcesActionRecorded::dispatch('resources.group-name-set', $locked->id, $locked->brand_id, ['event_id' => $locked->event_id, 'registration_id' => $locked->registration_id, 'cleared' => $value === null]);
                }
            }

            // Refresh the caller's instance so it reads what was written.
            $claim->setRawAttributes($locked->getAttributes(), true);

            return $claim;
        });
    }

    /**
     * Trimmed, or null for nothing. Refuses what has no business in a name
     * shown to strangers.
     *
     * @throws ValidationException keyed `groupName`
     */
    private function normalised(?string $name): ?string
    {
        if ($name === null) {
            return null;
        }

        // `\s` matches the Unicode spaces too under /u; a string that is not
        // valid UTF-8 makes preg_replace return null.
        $trimmed = preg_replace('/^\s+|\s+$/u', '', $name);

        if ($trimmed === null) {
            throw $this->refuse(__('The group name contains characters that are not allowed.'));
        }

        if ($trimmed === '') {
            return null;
        }

        // Control characters (also tab and line breaks), format characters
        // (bidi overrides, zero-width joiners) and line/paragraph separators.
        if (preg_match('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $trimmed) === 1) {
            throw $this->refuse(__('The group name contains characters that are not allowed.'));
        }

        if (mb_strlen($trimmed) > self::MAX_LENGTH) {
            throw $this->refuse(__('The group name may be at most :count characters long.', ['count' => self::MAX_LENGTH]));
        }

        return $trimmed;
    }

    /** The registrant's window closes when the event starts (the projected window's start). */
    private function hasStarted(ResourceClaim $claim): bool
    {
        $window = ResourceEventWindow::forEvent($claim->brand_id, $claim->event_id);

        return $window !== null && $window->hasStarted();
    }

    private function refuse(string $message): ValidationException
    {
        return ValidationException::withMessages(['groupName' => $message]);
    }
}
