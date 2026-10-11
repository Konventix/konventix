<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Konventix\Community\Events\ProfileFieldsResetRequested;
use Konventix\Identity\Actions\UpdateMembershipImage;
use Konventix\Identity\Events\BrandMembershipProfileUpdated;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\MediaUsage;

/**
 * #110: Community asks, Identity resets. The columns go to null, the avatar
 * and banner usages are released, and Identity's own events carry the new
 * state so every projection converges.
 */
function profileResetRequest(User $user, string $brandId, array $fields): ProfileFieldsResetRequested
{
    return new ProfileFieldsResetRequested((string) $user->getKey(), $brandId, $fields, (string) User::factory()->create()->getKey());
}

it('clears the chosen columns and announces the new profile', function (): void {
    $brand = $this->withBrand();
    $user = User::factory()->create(['tagline' => 'Mine', 'status_emoji' => '🚀', 'social_links' => ['x' => 'ada']]);
    BrandMembership::factory()->create(['user_id' => $user->getKey(), 'brand_id' => $brand->getKey()]);
    Event::fake([UserProfileUpdated::class]);

    event(profileResetRequest($user, (string) $brand->getKey(), ['tagline', 'social_links']));

    $user->refresh();
    expect($user->tagline)->toBeNull()
        ->and($user->social_links)->toBeNull()
        ->and($user->status_emoji)->toBe('🚀');

    Event::assertDispatched(UserProfileUpdated::class, fn (UserProfileUpdated $event): bool => $event->tagline === null
        && $event->socialLinks === []
        && $event->statusEmoji === '🚀');
});

it('removes the avatar and releases its media usage for that brand', function (): void {
    $brand = $this->withBrand();
    $user = User::factory()->create();
    $membership = BrandMembership::factory()->create(['user_id' => $user->getKey()]);
    Storage::fake('media');
    $this->actingAs($user);
    app(UpdateMembershipImage::class)->set($user, 'avatar', UploadedFile::fake()->image('face.png', 400, 400));
    $mediaId = $membership->refresh()->avatar_media_id;
    expect($mediaId)->not->toBeNull();
    Event::fake([BrandMembershipProfileUpdated::class]);

    event(profileResetRequest($user, (string) $brand->getKey(), ['avatar']));

    expect($membership->refresh()->avatar_media_id)->toBeNull()
        ->and(MediaUsage::withoutBrandScope()->where('media_item_id', $mediaId)->where('entity_id', $membership->getKey())->exists())->toBeFalse();
    Event::assertDispatched(BrandMembershipProfileUpdated::class, fn (BrandMembershipProfileUpdated $event): bool => $event->avatarUrl === null);
});

it('skips images for a person with no membership on that brand and changes no column', function (): void {
    $brand = $this->withBrand();
    $user = User::factory()->create(['tagline' => 'Mine']);
    Event::fake([UserProfileUpdated::class, BrandMembershipProfileUpdated::class]);

    event(profileResetRequest($user, (string) $brand->getKey(), ['banner']));

    expect($user->refresh()->tagline)->toBe('Mine');
    Event::assertNotDispatched(UserProfileUpdated::class);
    Event::assertNotDispatched(BrandMembershipProfileUpdated::class);
});

it('removes the banner and releases its media usage for that brand', function (): void {
    $brand = $this->withBrand();
    $user = User::factory()->create();
    $membership = BrandMembership::factory()->create(['user_id' => $user->getKey()]);
    Storage::fake('media');
    $this->actingAs($user);
    app(UpdateMembershipImage::class)->set($user, 'banner', UploadedFile::fake()->image('wide.png', 1200, 300));
    $mediaId = $membership->refresh()->banner_media_id;
    expect($mediaId)->not->toBeNull()
        ->and(MediaUsage::withoutBrandScope()->where('media_item_id', $mediaId)->where('entity_id', $membership->getKey())->exists())->toBeTrue();

    event(profileResetRequest($user, (string) $brand->getKey(), ['banner']));

    expect($membership->refresh()->banner_media_id)->toBeNull()
        ->and(MediaUsage::withoutBrandScope()->where('media_item_id', $mediaId)->where('entity_id', $membership->getKey())->exists())->toBeFalse();
});

it('is idempotent when the same reset request is delivered twice', function (): void {
    $brand = $this->withBrand();
    $user = User::factory()->create(['tagline' => 'Mine', 'status_emoji' => '🚀']);
    $membership = BrandMembership::factory()->create(['user_id' => $user->getKey()]);
    Storage::fake('media');
    $this->actingAs($user);
    app(UpdateMembershipImage::class)->set($user, 'avatar', UploadedFile::fake()->image('face.png', 400, 400));
    $request = profileResetRequest($user, (string) $brand->getKey(), ['tagline', 'avatar']);

    event($request);
    event($request);

    expect($user->refresh()->tagline)->toBeNull()
        ->and($user->status_emoji)->toBe('🚀')
        ->and($membership->refresh()->avatar_media_id)->toBeNull()
        ->and(MediaUsage::withoutBrandScope()->where('entity_id', $membership->getKey())->count())->toBe(0);
});
