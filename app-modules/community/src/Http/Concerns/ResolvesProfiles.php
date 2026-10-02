<?php

declare(strict_types=1);

namespace Konventix\Community\Http\Concerns;

use Illuminate\Http\Request;
use Konventix\Community\Models\CommunityMember;
use Konventix\Community\Models\CommunityProfile;
use Konventix\Community\Profiles\ProfileAccess;

/**
 * The HTTP face of `ProfileAccess`, which holds the whole visibility gate
 * (ADR-0052): every denial there is a `null`, every denial here a 404 —
 * never 403, never a login redirect (ADR-0051 §7).
 */
trait ResolvesProfiles
{
    /**
     * @return array{profile: CommunityProfile, member: CommunityMember, viewerIsMember: bool}
     */
    protected function resolveProfileOrFail(Request $request, string $username): array
    {
        $resolved = app(ProfileAccess::class)->resolve($username, $request->user());

        abort_if($resolved === null, 404);

        return $resolved;
    }

    /**
     * The gate for comments (Task 9): every visibility's wall stays
     * internal-scope (ADR-0052 §2), so on top of `resolveProfileOrFail`'s
     * own visibility check — which a `public` profile passes for anyone,
     * guests included — this additionally requires the viewer to BE a
     * signed-in member of this brand. Same 404, never a 403 or a login
     * redirect: a guest or non-member reading or writing a comment on a
     * `public` profile must not be able to tell the wall exists.
     *
     * @return array{profile: CommunityProfile, member: CommunityMember, viewerIsMember: bool}
     */
    protected function resolveProfileForMemberOrFail(Request $request, string $username): array
    {
        $resolved = $this->resolveProfileOrFail($request, $username);

        abort_unless($resolved['viewerIsMember'], 404);

        return $resolved;
    }
}
