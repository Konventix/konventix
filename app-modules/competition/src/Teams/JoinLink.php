<?php

declare(strict_types=1);

namespace Konventix\Competition\Teams;

use Konventix\Platform\Brands\BrandUrl;
use Konventix\Platform\Models\Brand;

/**
 * The deep link a captain hands to their team: the join form with the code
 * already typed in (`/my/tournaments/join?code=`, design §5.2, D-CMP-47).
 *
 * Absolute and on the brand's own host, because it is meant to leave the page
 * — pasted into Discord, or encoded in the QR code a phone scans — and a
 * relative path means nothing there. Null for a brand that answers on no
 * domain yet; the page then shows the code alone.
 */
final class JoinLink
{
    public function __construct(private readonly BrandUrl $urls) {}

    public function for(string $brandId, string $inviteCode): ?string
    {
        $brand = Brand::query()->withoutGlobalScopes()->find($brandId);
        $base = $brand === null ? null : $this->urls->baseFor($brand);

        return $base === null
            ? null
            : $base.route('competition.my.join', ['code' => InviteCode::normalize($inviteCode)], false);
    }
}
