<?php

declare(strict_types=1);

namespace Konventix\Community\Profiles;

use Illuminate\Contracts\Auth\Authenticatable;
use Konventix\Community\Models\CommunityEventParticipation;
use Konventix\Community\Models\CommunityMember;
use Konventix\Community\Models\CommunityProfile;

/**
 * The whole visibility gate in one place (ADR-0052, superseding ADR-0051
 * §7's original members-only-everywhere matrix): a subject must have a
 * profile AND a `CommunityMember` row on THIS brand under every
 * visibility — whether a person is a member of a brand is itself personal
 * data, so no answer may differ on that question alone. `internal` (the
 * default) additionally requires a signed-in viewer with their own
 * `CommunityMember` row on this brand; `event` additionally requires a
 * shared CONFIRMED event participation on this brand; `public` has no
 * viewer checks at all, guests included.
 *
 * Every denial is `null` — a moderator's block of the member row (#110) is one
 * more denial — which the HTTP face (`Queries\ProfileQuery`) turns
 * into a 404 — never 403, never a login redirect, because the route is
 * deliberately NOT in an auth group (ADR-0051 §7). The profile subject type
 * of the interactions service (ADR-0076) asks the same question.
 *
 * Comments stay internal-scope under every visibility (ADR-0052 §2): the
 * `viewerIsMember` flag returned here is exactly the `internal` check, so a
 * caller can gate comment-eligibility on it without re-deriving the logic.
 */
final class ProfileAccess
{
    /**
     * @return array{profile: CommunityProfile, member: CommunityMember, viewerIsMember: bool}|null
     */
    public function resolve(string $username, ?Authenticatable $viewer): ?array
    {
        $profile = CommunityProfile::query()
            ->whereRaw('lower(username) = ?', [mb_strtolower($username)])
            ->first();

        return $profile === null ? null : $this->gate($profile, $viewer);
    }

    /**
     * @return array{profile: CommunityProfile, member: CommunityMember, viewerIsMember: bool}|null
     */
    public function resolveById(string $userId, ?Authenticatable $viewer): ?array
    {
        $profile = CommunityProfile::query()->whereKey($userId)->first();

        return $profile === null ? null : $this->gate($profile, $viewer);
    }

    /**
     * @return array{profile: CommunityProfile, member: CommunityMember, viewerIsMember: bool}|null
     */
    private function gate(CommunityProfile $profile, ?Authenticatable $viewer): ?array
    {
        $member = CommunityMember::query()->where('user_id', $profile->getKey())->first();

        if ($member === null) {
            return null;
        }

        // A profile blocked on this brand has no page here for anybody, its
        // owner included; the person's other brands are untouched (#110).
        if ($member->isHidden()) {
            return null;
        }

        $viewerIsMember = $this->viewerIsMember($viewer);

        $allowed = match ($profile->visibility) {
            CommunityProfile::VISIBILITY_PUBLIC => true,
            CommunityProfile::VISIBILITY_INTERNAL => $viewerIsMember,
            CommunityProfile::VISIBILITY_EVENT => $viewerIsMember && $this->sharesConfirmedEvent($viewer, $profile),
            default => false,
        };

        return $allowed ? ['profile' => $profile, 'member' => $member, 'viewerIsMember' => $viewerIsMember] : null;
    }

    /**
     * Whether the viewer holds their own `CommunityMember` row on this
     * brand — the `internal` check, and the comment-eligibility flag
     * (ADR-0052 §2). A guest never is.
     */
    public function viewerIsMember(?Authenticatable $viewer): bool
    {
        return $viewer !== null
            && CommunityMember::query()->where('user_id', (string) $viewer->getAuthIdentifier())->exists();
    }

    /**
     * `event` visibility is `internal`'s checks plus a shared CONFIRMED
     * event participation on this brand (ADR-0052 §3) — sourced from
     * Community's own `community_event_participations` read model, never
     * from Registration's tables (ADR-0004).
     */
    private function sharesConfirmedEvent(?Authenticatable $viewer, CommunityProfile $profile): bool
    {
        if ($viewer === null) {
            return false;
        }

        $viewerEventIds = CommunityEventParticipation::query()
            ->where('user_id', (string) $viewer->getAuthIdentifier())
            ->where('confirmed', true)
            ->pluck('event_id');

        return $viewerEventIds->isNotEmpty() && CommunityEventParticipation::query()
            ->where('user_id', $profile->getKey())
            ->where('confirmed', true)
            ->whereIn('event_id', $viewerEventIds)
            ->exists();
    }
}
