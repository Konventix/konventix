<?php

declare(strict_types=1);

namespace Konventix\Identity\Profile;

use Konventix\Identity\Models\BrandMembership;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Media\MediaLibrary;

/**
 * The avatar URL behind the shared `auth.user` prop (ADR-0051 §5): the
 * current brand membership's `avatar_media_id`, resolved through Platform's
 * sanctioned media API — never a `MediaItem` read from outside Platform
 * (ADR-0035).
 *
 * `BrandContext` is resolved at call time rather than injected, because it
 * is a scoped binding and this resolver itself must not capture a per-request
 * value at construction (Octane, ADR-0029): on the admin console host, or
 * anywhere else no brand resolves, there is no brand-scoped membership to
 * read and the initials fallback renders instead.
 *
 * Cached per user in `BrandCache` for ten minutes; `ForgetAvatarUrl` forgets
 * it on a membership change (0.24.2 B11).
 */
final class AvatarUrlResolver
{
    private const int TTL_SECONDS = 600;

    public function __construct(private readonly MediaLibrary $media) {}

    public function forUser(string $userId): ?string
    {
        $brandId = app(BrandContext::class)->id();

        if ($brandId === null) {
            return null;
        }

        /** @var array{url: string|null} $cached */
        $cached = app(BrandCache::class)->remember(
            $brandId,
            self::key($userId),
            fn (): array => ['url' => $this->resolve($userId)],
            self::TTL_SECONDS,
        );

        return $cached['url'];
    }

    public static function forget(string $brandId, string $userId): void
    {
        app(BrandCache::class)->forget($brandId, self::key($userId));
    }

    private static function key(string $userId): string
    {
        return "avatar:{$userId}";
    }

    private function resolve(string $userId): ?string
    {
        /** @var string|null $mediaId */
        $mediaId = BrandMembership::query()->where('user_id', $userId)->value('avatar_media_id');

        if ($mediaId === null) {
            return null;
        }

        return $this->media->urlFor($mediaId, 'thumb', absolute: false) ?? $this->media->urlFor($mediaId, absolute: false);
    }
}
