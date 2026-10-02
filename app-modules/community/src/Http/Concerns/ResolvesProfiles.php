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
}
