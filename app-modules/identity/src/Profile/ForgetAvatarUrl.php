<?php

declare(strict_types=1);

namespace Konventix\Identity\Profile;

use Illuminate\Support\Facades\DB;
use Konventix\Identity\Models\BrandMembership;

/**
 * Observer for `BrandMembership` (0.24.2 B11): a changed or removed avatar
 * drops the member's cached URL after commit, so the next request resolves
 * it again. Writes that bypass Eloquent (the account merge's column move)
 * are covered by the ten-minute TTL.
 */
final class ForgetAvatarUrl
{
    public function saved(BrandMembership $membership): void
    {
        if ($membership->wasRecentlyCreated || $membership->wasChanged('avatar_media_id')) {
            $this->forget($membership);
        }
    }

    public function deleted(BrandMembership $membership): void
    {
        $this->forget($membership);
    }

    private function forget(BrandMembership $membership): void
    {
        $brandId = (string) $membership->brand_id;
        $userId = (string) $membership->user_id;

        DB::afterCommit(static function () use ($brandId, $userId): void {
            AvatarUrlResolver::forget($brandId, $userId);
        });
    }
}
