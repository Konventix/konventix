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
        // A strict filter: a tagline of "0" is content a moderator must see.
        $parts = array_values(array_filter(
            [$profile->tagline, $profile->status_emoji],
            static fn (?string $part): bool => $part !== null && $part !== '',
        ));

        // The column is JSON written by another module's event: trust no value type.
        $links = $profile->getAttribute('social_links');

        foreach (is_array($links) ? $links : [] as $network => $handle) {
            if (is_string($handle)) {
                $parts[] = $network.': '.$handle;
            }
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
