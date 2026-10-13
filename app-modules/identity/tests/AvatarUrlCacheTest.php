<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Identity\Profile\AvatarUrlResolver;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\MediaItem;

beforeEach(function (): void {
    Storage::fake('media');
    config(['cache.stores.brand-avatar' => ['driver' => 'array', 'serialize' => true], 'cache.brand_store' => 'brand-avatar']);
});

function avatarCacheMember(Brand $brand): array
{
    $user = User::factory()->create();
    $media = MediaItem::factory()->make();
    $media->brand_id = $brand->getKey();
    $media->save();
    $membership = BrandMembership::factory()->create(['user_id' => $user->getKey(), 'avatar_media_id' => $media->getKey()]);

    return [$user, $membership, $media];
}

it('resolves an avatar URL from the database once, then from the cache', function (): void {
    $brand = $this->withBrand();
    [$user] = avatarCacheMember($brand);
    $id = (string) $user->getKey();

    $cold = queryBudgetQueries(function () use ($brand, $id): void {
        $this->withBrand($brand);
        app(AvatarUrlResolver::class)->forUser($id);
    });
    $warm = queryBudgetQueries(function () use ($brand, $id, &$url): void {
        $this->withBrand($brand);
        $url = app(AvatarUrlResolver::class)->forUser($id);
    });

    expect($cold)->not->toBe([])
        ->and($warm)->toBe([])
        ->and($url)->not->toBeNull();
});

it('caches "no avatar" too', function (): void {
    $brand = $this->withBrand();
    $user = User::factory()->create();
    BrandMembership::factory()->create(['user_id' => $user->getKey(), 'avatar_media_id' => null]);

    $resolve = function () use ($brand, $user): ?string {
        $this->withBrand($brand);

        return app(AvatarUrlResolver::class)->forUser((string) $user->getKey());
    };

    queryBudgetQueries($resolve);
    $warm = queryBudgetQueries(fn () => expect($resolve())->toBeNull());

    expect($warm)->toBe([]);
});

it('shows a changed or removed avatar on the next request', function (): void {
    $brand = $this->withBrand();
    [$user, $membership] = avatarCacheMember($brand);
    $id = (string) $user->getKey();
    expect(app(AvatarUrlResolver::class)->forUser($id))->not->toBeNull();

    $membership->update(['avatar_media_id' => null]);

    app()->forgetScopedInstances();
    $this->withBrand($brand);
    expect(app(AvatarUrlResolver::class)->forUser($id))->toBeNull();
});

it('keeps one member change away from another member', function (): void {
    $brand = $this->withBrand();
    [$user] = avatarCacheMember($brand);
    $other = User::factory()->create();
    $otherMembership = BrandMembership::factory()->create(['user_id' => $other->getKey(), 'avatar_media_id' => null]);
    queryBudgetQueries(function () use ($brand, $user): void {
        $this->withBrand($brand);
        app(AvatarUrlResolver::class)->forUser((string) $user->getKey());
    });

    $otherMembership->update(['first_seen_at' => now()]);

    app()->forgetScopedInstances();
    $warm = queryBudgetQueries(function () use ($brand, $user): void {
        $this->withBrand($brand);
        app(AvatarUrlResolver::class)->forUser((string) $user->getKey());
    });
    expect($warm)->toBe([]);
});

it('caches a host-independent avatar URL so another host of the brand gets a valid one', function (): void {
    config(['filesystems.disks.media.public_direct' => false]);
    $brand = $this->withBrand();
    [$user] = avatarCacheMember($brand);
    $id = (string) $user->getKey();

    URL::forceRootUrl('https://first.example');
    $first = app(AvatarUrlResolver::class)->forUser($id);

    URL::forceRootUrl('https://second.example');
    app()->forgetScopedInstances();
    $this->withBrand($brand);
    $second = app(AvatarUrlResolver::class)->forUser($id);

    expect($first)->toStartWith('/')
        ->and($second)->toBe($first);
});

it('forgets both users when a membership moves to another account', function (): void {
    $brand = $this->withBrand();
    [$old, $membership] = avatarCacheMember($brand);
    $new = User::factory()->create();
    $resolve = function (User $user) use ($brand): ?string {
        app()->forgetScopedInstances();
        $this->withBrand($brand);

        return app(AvatarUrlResolver::class)->forUser((string) $user->getKey());
    };

    expect($resolve($old))->not->toBeNull()
        ->and($resolve($new))->toBeNull();

    $membership->update(['user_id' => $new->getKey()]);

    expect($resolve($old))->toBeNull()
        ->and($resolve($new))->not->toBeNull();
});
