<?php

declare(strict_types=1);

namespace Konventix\Community\Profiles;

use Konventix\Community\Models\CommunityProfile;

/**
 * The profile fields a moderator reads and (Task 9.3) may reset. Keys are the
 * vocabulary of `ProfileFieldsResetRequested`.
 */
final class ProfileFields
{
    /** @var list<string> */
    public const array KEYS = ['tagline', 'status_emoji', 'social_links', 'avatar', 'banner'];

    /**
     * What the moderation queue quotes for a reported profile: the free-text
     * fields, joined, or null when the profile carries none.
     */
    public static function excerpt(CommunityProfile $profile): ?string
    {
        $parts = array_values(array_filter([$profile->tagline, $profile->status_emoji]));

        foreach ($profile->social_links ?? [] as $network => $handle) {
            $parts[] = $network.': '.$handle;
        }

        return $parts === [] ? null : implode(' · ', $parts);
    }
}
