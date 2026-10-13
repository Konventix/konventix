<?php

declare(strict_types=1);

namespace Konventix\Identity\Profile;

use Illuminate\Support\Facades\DB;
use Konventix\Identity\Models\BrandMembership;

/**
 * Observer for `BrandMembership` (0.24.2 B11): a changed or removed avatar
 * drops the member's cached URL after commit, so the next request resolves
 * it again. Writes that bypass Eloquent (the account merge's column move)
 * are covered by the ten-minute TTL. A `user_id` change (the merge moving a
 * membership through Eloquent) forgets the old and the new user.
 */
final class ForgetAvatarUrl
{
    public function saved(BrandMembership $membership): void
    {
        if ($membership->wasRecentlyCreated || $membership->wasChanged(['avatar_media_id', 'user_id'])) {
            $this->forget($membership);
        }

        // An account merge moves the membership to another user: the old
        // user's cached URL (and the new user's "no avatar") are both stale.
        if ($membership->wasChanged('user_id')) {
            $this->forget($membership, (string) $membership->getRawOriginal('user_id'));
        }
    }

    public function deleted(BrandMembership $membership): void
    {
        $this->forget($membership);
    }

    private function forget(BrandMembership $membership, ?string $userId = null): void
    {
        $brandId = (string) $membership->brand_id;
        $userId ??= (string) $membership->user_id;

        DB::afterCommit(static function () use ($brandId, $userId): void {
            AvatarUrlResolver::forget($brandId, $userId);
        });
    }
}
