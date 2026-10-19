<?php

declare(strict_types=1);

namespace Konventix\Identity\Profile;

use Illuminate\Validation\ValidationException;
use Konventix\Identity\Events\BrandMembershipProfileUpdated;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Media\MediaLibrary;

/**
 * Where a member's avatar and banner point (step-5 R56): the shared half of
 * `SetMembershipImage`, `RemoveMembershipImage` and `CopySteamAvatar`. Not an
 * operation of its own — the three Actions are, and they decide who may.
 * Errors stay keyed `file`; `CopySteamAvatar` remaps them to `steam`.
 */
final readonly class MembershipImages
{
    public function __construct(private MediaLibrary $media) {}

    public function pointAt(User $user, string $kind, string $mediaId): void
    {
        $membership = $this->membershipFor($user);
        $column = $kind.'_media_id';
        $previous = $membership->{$column};

        if (! $this->media->belongsToBrand($mediaId, $membership->brand_id)) {
            throw ValidationException::withMessages(['file' => __('Choose an image from this brand.')]);
        }

        $this->media->recordUsage($mediaId, 'identity', 'membership', $membership->getKey());
        $membership->forceFill([$column => $mediaId])->save();

        if ($previous !== null && $previous !== $mediaId) {
            $this->media->releaseUsage($previous, 'identity', 'membership', $membership->getKey());
        }

        $this->announce($membership);
    }

    public function clear(User $user, string $kind): void
    {
        $membership = $this->membershipFor($user);
        $column = $kind.'_media_id';

        if ($membership->{$column} !== null) {
            $this->media->releaseUsage($membership->{$column}, 'identity', 'membership', $membership->getKey());
            $membership->forceFill([$column => null])->save();
        }

        $this->announce($membership);
    }

    private function membershipFor(User $user): BrandMembership
    {
        $membership = BrandMembership::query()->where('user_id', $user->getKey())->first();

        if ($membership === null) {
            // A face is shown to a brand's community; without a membership
            // there is no community to show it to.
            throw ValidationException::withMessages(['file' => __('You are not a member of this brand yet.')]);
        }

        return $membership;
    }

    private function announce(BrandMembership $membership): void
    {
        event(new BrandMembershipProfileUpdated(
            userId: $membership->user_id,
            brandId: $membership->brand_id,
            avatarUrl: $this->urlOrNull($membership->avatar_media_id),
            bannerUrl: $this->urlOrNull($membership->banner_media_id),
            firstSeenAt: $membership->first_seen_at->toIso8601String(),
            updatedAt: now()->toIso8601String(),
        ));
    }

    private function urlOrNull(?string $mediaId): ?string
    {
        return $mediaId === null ? null : ($this->media->urlFor($mediaId, 'thumb') ?? $this->media->urlFor($mediaId));
    }
}
