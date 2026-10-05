<?php

declare(strict_types=1);

namespace Konventix\Community\Actions;

use BackedEnum;
use Konventix\Community\Data\RoomHeartbeatData;
use Konventix\Community\Enums\ConnectionStatus;
use Konventix\Community\Enums\PresenceScope;
use Konventix\Community\Presence\RoomPresence;
use Konventix\Community\Rooms\RoomAccess;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Rooms\RoomSubjectKind;
use LogicException;

/**
 * "This account is connected and looking at this room" (spec A5), as an
 * authorizing Action (ADR-0015, spec D2).
 *
 * **The capability is only "a signed-in person"** (`Capability::Authenticated`);
 * the real rule is `authorize()`: `RoomAccess::readableSubject()` — the
 * subject type must exist for the brand, the subject must be this brand's
 * and say read for this account, or the account must moderate (S15-8: a
 * moderator reads every room on the brand and is not evicted by a bare
 * `canRead`). The same answer the generic room routes and the history
 * fetch use. A refusal (no such kind, module off, no such subject, not a
 * reader any more) is an `AuthorizationDenied`, audited as
 * `authorization.denied`, which the controller answers with a 404 and a
 * `leave: true` body.
 *
 * `authorize()` is pure: it never creates the room and never evicts anyone.
 * Taking a person off the list after a denial is `LeavePresence`'s job, which
 * the controller dispatches next. The engine (`RoomPresence`) still checks
 * through `ConnectionState::enterRoom()` — one more refusal path for the
 * window between the two decisions.
 */
final class RecordPresenceBeat implements AuthorizesRows, AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $kind = RoomSubjectKind::tryFrom((string) ($arguments[0] ?? ''));
        $subjectId = (string) ($arguments[1] ?? '');

        if ($actor->principal === null || $kind === null || $subjectId === '') {
            return false;
        }

        return app(RoomAccess::class)->readableSubject($actor->principal, $kind, $subjectId) !== null;
    }

    public function handle(string $kind, string $subjectId, ConnectionStatus $status, PresenceScope $scope = PresenceScope::Room): RoomHeartbeatData
    {
        $principal = app(ActorContext::class)->current()->principal
            ?? throw new LogicException('A presence beat needs a signed-in account.');

        return app(RoomPresence::class)->beat(RoomSubjectKind::tryFrom($kind), $subjectId, $principal, $status, $scope);
    }
}
