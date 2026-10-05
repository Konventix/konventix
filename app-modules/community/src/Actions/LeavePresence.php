<?php

declare(strict_types=1);

namespace Konventix\Community\Actions;

use BackedEnum;
use Konventix\Community\Enums\PresenceScope;
use Konventix\Community\Presence\RoomPresence;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Rooms\RoomSubjectKind;
use LogicException;

/**
 * "This account is no longer looking at this room" (spec A5), as an
 * authorizing Action (ADR-0015, spec D2).
 *
 * **Leaving needs no room authorisation**: it removes exactly the caller's
 * own member and can only narrow what a room discloses — and a person who
 * just lost access must still be able to be taken off the list, which is why
 * the controller dispatches this after a denied beat. So `authorize()` asks
 * only that the actor is an account. It never creates a room (#324).
 */
final class LeavePresence implements AuthorizesRows, AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $actor->principal !== null;
    }

    public function handle(string $kind, string $subjectId, ?PresenceScope $scope = null): void
    {
        $principal = app(ActorContext::class)->current()->principal
            ?? throw new LogicException('Leaving presence needs a signed-in account.');

        app(RoomPresence::class)->leave(RoomSubjectKind::tryFrom($kind), $subjectId, $principal, $scope);
    }
}
