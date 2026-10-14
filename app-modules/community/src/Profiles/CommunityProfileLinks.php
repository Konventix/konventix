<?php

declare(strict_types=1);

namespace Konventix\Community\Profiles;

use Illuminate\Contracts\Auth\Authenticatable;
use Konventix\Community\Models\CommunityEventParticipation;
use Konventix\Community\Models\CommunityMember;
use Konventix\Community\Models\CommunityProfile;
use Konventix\Platform\Users\ProfileLinks;

/**
 * `ProfileAccess::resolve()`'s verdict for a whole list at once, for the
 * modules that print profile links: a handful of queries per page, never
 * one per row. The rule is the same one — a profile and a visible member row
 * on this brand, then the visibility (`public` / `internal` / `event`) —
 * restated set-wise, and `CommunityProfileLinksTest` pins the two together.
 */
final class CommunityProfileLinks implements ProfileLinks
{
    public function __construct(private readonly ProfileAccess $access) {}

    public function openable(array $userIds, ?Authenticatable $viewer): array
    {
        $ids = array_values(array_unique(array_filter($userIds)));

        if ($ids === []) {
            return [];
        }

        $visible = CommunityMember::query()
            ->whereIn('user_id', $ids)
            ->whereNull('hidden_at')
            ->pluck('user_id')
            ->all();

        if ($visible === []) {
            return [];
        }

        $visibility = CommunityProfile::query()
            ->whereKey($visible)
            ->pluck('visibility', 'id');

        $viewerIsMember = $visibility->contains(fn (string $value): bool => $value !== CommunityProfile::VISIBILITY_PUBLIC)
            && $this->access->viewerIsMember($viewer);

        $shared = $viewerIsMember && $visibility->contains(CommunityProfile::VISIBILITY_EVENT)
            ? $this->sharingAConfirmedEvent($viewer, array_values($visibility->filter(fn (string $value): bool => $value === CommunityProfile::VISIBILITY_EVENT)->keys()->map(fn (mixed $id): string => (string) $id)->all()))
            : [];

        return array_values($visibility->filter(fn (string $value, string $id): bool => match ($value) {
            CommunityProfile::VISIBILITY_PUBLIC => true,
            CommunityProfile::VISIBILITY_INTERNAL => $viewerIsMember,
            CommunityProfile::VISIBILITY_EVENT => in_array($id, $shared, true),
            default => false,
        })->keys()->map(fn (mixed $id): string => (string) $id)->all());
    }

    /**
     * @param  list<string>  $userIds
     * @return list<string>
     */
    private function sharingAConfirmedEvent(?Authenticatable $viewer, array $userIds): array
    {
        $viewerEventIds = CommunityEventParticipation::query()
            ->where('user_id', (string) $viewer?->getAuthIdentifier())
            ->where('confirmed', true)
            ->pluck('event_id');

        if ($viewerEventIds->isEmpty()) {
            return [];
        }

        return array_values(CommunityEventParticipation::query()
            ->whereIn('user_id', $userIds)
            ->where('confirmed', true)
            ->whereIn('event_id', $viewerEventIds)
            ->distinct()
            ->pluck('user_id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all());
    }
}
