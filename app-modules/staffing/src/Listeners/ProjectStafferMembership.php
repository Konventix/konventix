<?php

declare(strict_types=1);

namespace Konventix\Staffing\Listeners;

use Konventix\Identity\Events\BrandMembershipProfileUpdated;
use Konventix\Staffing\Models\StafferMembership;

/**
 * One row per brand and account, carrying the per-brand avatar (design
 * §3.1). The brand comes from the payload, never from ambient context
 * (ADR-0010), hence `withoutBrandScope()` and a force-filled `brand_id`.
 */
final class ProjectStafferMembership
{
    public function handle(BrandMembershipProfileUpdated $event): void
    {
        $membership = StafferMembership::withoutBrandScope()
            ->where('brand_id', $event->brandId)
            ->where('user_id', $event->userId)
            ->first() ?? new StafferMembership(['user_id' => $event->userId]);

        $membership->forceFill([
            'brand_id' => $event->brandId,
            'avatar_url' => $event->avatarUrl,
            'first_seen_at' => $event->firstSeenAt,
        ])->save();
    }
}
