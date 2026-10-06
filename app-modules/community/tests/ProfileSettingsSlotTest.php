<?php

declare(strict_types=1);

use Inertia\Testing\AssertableInertia;
use Konventix\Community\Actions\HideProfile;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Brand;

/**
 * #110: the settings page links to the person's own profile ("as others see
 * it") and, when a moderator blocked it, says so with the reason. Community
 * contributes this through the `settings.profile` slot, so Identity never
 * learns the profile page exists and a brand with Community off sees nothing.
 */
it('contributes the profile link to the settings page', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $owner = communityModeratedAccount((string) $brand->getKey(), 'wallowner');

    $this->actingAs($owner)->get('/settings/profile')->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('slots', 1)
            ->where('slots.0.component', 'community/ProfileLinkCard')
            ->where('slots.0.props.profileUrl', '/u/wallowner')
            ->where('slots.0.props.hidden', false)
            ->where('slots.0.props.hiddenReason', null));
});

it('says that the profile is blocked, with the reason, and offers no link', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $brandId = (string) $brand->getKey();
    $owner = communityModeratedAccount($brandId, 'wallowner');
    app(ActionDispatcher::class)->as(Actor::system('test'))
        ->dispatch(HideProfile::class, (string) $owner->getKey(), $brandId, 'Insulting tagline', (string) User::factory()->create()->getKey());

    $this->actingAs($owner)->get('/settings/profile')->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('slots.0.props.profileUrl', null)
            ->where('slots.0.props.hidden', true)
            ->where('slots.0.props.hiddenReason', 'Insulting tagline'));
});

it('shows the block only on the brand it was made on', function (): void {
    $brandA = $this->withBrand();
    $this->activateModule('community', $brandA);
    $brandB = Brand::factory()->create();
    $this->activateModule('community', $brandB);
    $owner = communityModeratedAccount((string) $brandA->getKey(), 'wallowner');
    event(communityWallMembershipFor((string) $owner->getKey(), (string) $brandB->getKey()));
    app(ActionDispatcher::class)->as(Actor::system('test'))
        ->dispatch(HideProfile::class, (string) $owner->getKey(), (string) $brandB->getKey(), 'Elsewhere', (string) User::factory()->create()->getKey());

    // Signed in on brand A, where nothing was blocked: the link, no notice.
    $this->actingAs($owner)->get('/settings/profile')->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('slots.0.props.hidden', false)
            ->where('slots.0.props.profileUrl', '/u/wallowner'));
});

it('contributes nothing where Community is off', function (): void {
    $this->withBrand();
    $owner = User::factory()->create();

    $this->actingAs($owner)->get('/settings/profile')->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->has('slots', 0));
});
