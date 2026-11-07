<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Concerns;

use Illuminate\Support\Facades\Auth;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;

/**
 * The one way a `/v1` controller names who is calling (#735). A console
 * controller passes `$request->user()->getAuthIdentifier()` into an Action as
 * `actorUserId` / `authorUserId` / `moderatorId`; on the token API that call
 * would put the token's ULID into a user column. The caller is either
 *
 * - a person (an MCP call runs as the person who consented), or
 * - an API token, which is its own actor: it has no user id, and the audit
 *   trail names it from the ambient actor (`actor_type` `api_token`).
 *
 * Rules for the Action behind the endpoint:
 *
 * - Prefer a nullable user column and `actorUserId()`: a token leaves it
 *   null and the audit entry says which token acted.
 * - Where the column is NOT NULL and a person is the point (a moderator who
 *   muted someone), use `requireActorUserId()`: a token is refused with 403
 *   rather than recorded as somebody it is not.
 * - Never read `Auth::user()->getAuthIdentifier()` or `$request->user()` in
 *   an API controller for this.
 */
trait ResolvesApiActor
{
    private function apiActor(): Actor
    {
        return Actor::fromPrincipal(Auth::user() ?? abort(401));
    }

    /** The person calling, or null for an API token. */
    private function actorUserId(): ?string
    {
        $actor = $this->apiActor();

        return $actor->type === ActorType::User ? $actor->id : null;
    }

    /** The person calling; an API token gets a 403, as it cannot be a person's column value. */
    private function requireActorUserId(): string
    {
        return $this->actorUserId() ?? abort(403, 'This needs a person; an API token cannot do it.');
    }

    private function calledByToken(): bool
    {
        return $this->apiActor()->type === ActorType::ApiToken;
    }
}
