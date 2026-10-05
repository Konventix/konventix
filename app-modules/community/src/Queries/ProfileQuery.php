<?php

declare(strict_types=1);

namespace Konventix\Community\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use Konventix\Community\Models\CommunityProfile;
use Konventix\Community\Profiles\ProfileAccess;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Authorization\Query;

/**
 * One account page at `/u/{username}` (ADR-0051 §7, ADR-0052), with the
 * brand's membership row eager-loaded for the avatar, banner and "member
 * since" (spec 0.21.0 D1). `Authenticated` for a signed-in viewer; a guest
 * reads as `Actor::system('community:public')`, which `for()` treats as no
 * viewer at all — so a guest sees exactly what `ProfileAccess` grants a
 * guest, a `public` profile and nothing else.
 *
 * The row carries `viewer_is_member` — `ProfileAccess`'s own answer to the
 * `internal` check, the page's comment-eligibility flag (ADR-0052 §2) — as a
 * selected column, so the page needs no second look at the viewer.
 *
 * The rule is `ProfileAccess`'s, unchanged: every refusal there is an
 * `AuthorizationDenied` here, which the page answers with 404 — never 403,
 * never a login redirect.
 *
 * @implements Query<CommunityProfile>
 */
final class ProfileQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    /**
     * @return Builder<CommunityProfile>
     */
    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $username = $arguments[0] ?? null;

        if (! is_string($username)) {
            throw new InvalidArgumentException('ProfileQuery reads exactly one username.');
        }

        $viewer = $actor->type === ActorType::User ? $actor->principal : null;
        $resolved = app(ProfileAccess::class)->resolve($username, $viewer);

        if ($resolved === null) {
            throw new AuthorizationDenied('This profile is not visible to this person.');
        }

        return CommunityProfile::query()
            ->select('community_profiles.*')
            ->selectRaw($resolved['viewerIsMember'] ? 'true as viewer_is_member' : 'false as viewer_is_member')
            ->whereKey($resolved['profile']->getKey())
            ->with('member');
    }
}
