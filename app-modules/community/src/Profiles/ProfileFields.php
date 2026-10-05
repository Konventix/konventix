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

    /**
     * @param  list<string>  $keys
     */
    public static function joined(array $keys, string $locale): string
    {
        return implode(', ', array_map(static fn (string $key): string => self::label($key, $locale), $keys));
    }

    /**
     * Every field a moderator may reset, key => label (the moderation queue's
     * checklist).
     *
     * @return array<string, string>
     */
    public static function labels(?string $locale = null): array
    {
        $labels = [];

        foreach (self::KEYS as $key) {
            $labels[$key] = self::label($key, $locale);
        }

        return $labels;
    }

    public static function label(string $key, ?string $locale = null): string
    {
        return match ($key) {
            'tagline' => __('Tagline', [], $locale),
            'status_emoji' => __('Status emoji', [], $locale),
            'social_links' => __('Social links', [], $locale),
            'avatar' => __('Avatar', [], $locale),
            'banner' => __('Banner', [], $locale),
            default => $key,
        };
    }
}
