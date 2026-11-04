<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Enums\ProfileVisibility;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Platform\Models\Brand;

/**
 * The `/settings/profile` form widened to the profile-of-record fields
 * (ADR-0051): username, tagline, status emoji, social links. The username
 * rules are shared with registration (`ProfileValidationRules::usernameRules()`,
 * #143); tagline, emoji and social links live only in `ProfileUpdateData`.
 */
function validProfilePayload(User $user, array $overrides = []): array
{
    return array_merge([
        'name' => $user->name,
        'email' => $user->email,
        'username' => 'ada-lovelace',
        'tagline' => 'First programmer',
        'statusEmoji' => '🚀',
        'socialLinks' => ['x' => 'ada', 'website' => 'https://example.test'],
        'visibility' => 'internal',
        'timezone' => 'Europe/Berlin',
    ], $overrides);
}

it('updates the profile-of-record', function (): void {
    $this->withBrand();
    $user = User::factory()->create();

    $this->actingAs($user)->patch('/settings/profile', [
        'name' => $user->name, 'email' => $user->email,
        'username' => 'ada-lovelace', 'tagline' => 'First programmer',
        'statusEmoji' => '🚀',
        'socialLinks' => ['x' => 'ada', 'website' => 'https://example.test'],
        'visibility' => 'internal',
        'timezone' => 'Europe/Berlin',
    ])->assertRedirect();

    $user->refresh();
    expect($user->username)->toBe('ada-lovelace')
        ->and($user->social_links)->toBe(['x' => 'ada', 'website' => 'https://example.test']);
});

it('refuses a reserved username', function (): void {
    $this->withBrand();
    $user = User::factory()->create();

    $this->actingAs($user)
        ->patch('/settings/profile', validProfilePayload($user, ['username' => 'admin']))
        ->assertInvalid(['username']);
});

it('refuses a taken username case-insensitively', function (): void {
    $this->withBrand();
    User::factory()->create(['username' => 'ada']);
    $user = User::factory()->create();

    // Capitals are a valid format since 2026-10-14; `ADA` collides with `ada`.
    $this->actingAs($user)
        ->patch('/settings/profile', validProfilePayload($user, ['username' => 'ADA']))
        ->assertInvalid(['username' => 'This username is already taken.']);

    $this->actingAs($user)
        ->patch('/settings/profile', validProfilePayload($user, ['username' => 'ada']))
        ->assertInvalid(['username']);
});

it('refuses a 141-character tagline', function (): void {
    $this->withBrand();
    $user = User::factory()->create();

    $this->actingAs($user)
        ->patch('/settings/profile', validProfilePayload($user, ['tagline' => str_repeat('a', 141)]))
        ->assertInvalid(['tagline']);
});

it('refuses more than one emoji grapheme and refuses plain ascii', function (): void {
    $this->withBrand();
    $user = User::factory()->create();

    $this->actingAs($user)
        ->patch('/settings/profile', validProfilePayload($user, ['statusEmoji' => '🚀🚀']))
        ->assertInvalid(['statusEmoji']);

    $this->actingAs($user)
        ->patch('/settings/profile', validProfilePayload($user, ['statusEmoji' => 'x']))
        ->assertInvalid(['statusEmoji']);
});

it('refuses an unknown social platform key', function (): void {
    $this->withBrand();
    $user = User::factory()->create();

    $this->actingAs($user)
        ->patch('/settings/profile', validProfilePayload($user, ['socialLinks' => ['myspace' => 'x']]))
        ->assertInvalid(['socialLinks']);
});

it('refuses a malformed platform handle', function (): void {
    $this->withBrand();
    $user = User::factory()->create();

    $this->actingAs($user)
        ->patch('/settings/profile', validProfilePayload($user, ['socialLinks' => ['x' => 'has spaces']]))
        ->assertInvalid(['socialLinks.x']);
});

it('keeps username unchanged when resubmitted by its owner', function (): void {
    $this->withBrand();
    $user = User::factory()->create(['username' => 'ada-lovelace']);

    $this->actingAs($user)
        ->patch('/settings/profile', validProfilePayload($user, ['username' => 'ada-lovelace']))
        ->assertValid(['username'])
        ->assertRedirect();
});

it('normalizes empty tagline and status emoji to null and empty social links to null', function (): void {
    $this->withBrand();
    $user = User::factory()->create();

    $this->actingAs($user)->patch('/settings/profile', [
        'name' => $user->name, 'email' => $user->email,
        'username' => 'ada-lovelace', 'tagline' => '', 'statusEmoji' => '',
        'socialLinks' => ['steam' => '', 'x' => ''],
        'visibility' => 'internal',
        'timezone' => 'Europe/Berlin',
    ])->assertRedirect();

    $user->refresh();
    expect($user->tagline)->toBeNull()
        ->and($user->status_emoji)->toBeNull()
        ->and($user->social_links)->toBeNull();
});

it('passes the current profile-of-record as a page prop', function (): void {
    $this->withBrand();
    $user = User::factory()->create([
        'username' => 'ada-lovelace',
        'tagline' => 'First programmer',
        'status_emoji' => '🚀',
        'social_links' => ['x' => 'ada'],
        'profile_visibility' => ProfileVisibility::Public,
    ]);

    $this->actingAs($user)
        ->get('/settings/profile')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('settings/Profile')
            ->where('profile.name', $user->name)
            ->where('profile.email', $user->email)
            ->where('profile.username', 'ada-lovelace')
            ->where('profile.tagline', 'First programmer')
            ->where('profile.statusEmoji', '🚀')
            ->where('profile.socialLinks', ['x' => 'ada'])
            ->where('profile.visibility', 'public'));
});

it('explains the expected shape of a malformed social handle', function (): void {
    $this->withBrand();
    $user = User::factory()->create();

    $this->actingAs($user)
        ->patch('/settings/profile', validProfilePayload($user, ['socialLinks' => ['x' => '@ada', 'website' => 'example.test']]))
        ->assertInvalid([
            'socialLinks.x' => 'X: the handle only, 1-15 letters, digits or _, without the @.',
            'socialLinks.website' => 'Website: a full address starting with http:// or https://.',
        ]);
});

/**
 * #648: the account holder changing their own address gets the confirmation
 * link on the new address, like the console path since #529. Either wording
 * counts as "a link": `identity.verify-email-change` for an account that had
 * a confirmed address, `identity.verify-email` for one that never had.
 */
function profileVerifyLinks(): Collection
{
    return Queue::pushed(
        SendQueuedMessage::class,
        fn (SendQueuedMessage $job): bool => in_array($job->message->templateKey, ['identity.verify-email', 'identity.verify-email-change'], true),
    );
}

it('mails one confirmation link to the new address on the brand host when the profile address changes', function (): void {
    $this->withBrand(Brand::factory()->withDomain('sxlan.profile.test')->create());
    $user = User::factory()->create(['email' => 'old@profile.test']);
    Queue::fake();

    $this->actingAs($user)
        ->patch('http://sxlan.profile.test/settings/profile', validProfilePayload($user, ['email' => 'new@profile.test']))
        ->assertRedirect();

    $user->refresh();
    expect($user->email)->toBe('new@profile.test')
        ->and($user->email_verified_at)->toBeNull();

    $links = profileVerifyLinks();
    expect($links)->toHaveCount(1)
        ->and($links->first()->message->templateKey)->toBe('identity.verify-email-change')
        ->and($links->first()->message->recipientEmail)->toBe('new@profile.test')
        ->and(parse_url($links->first()->message->payload->verifyUrl, PHP_URL_HOST))->toBe('sxlan.profile.test');
});

it('names the link in the toast after an address change and keeps the plain toast otherwise', function (): void {
    $this->withBrand();
    $user = User::factory()->create(['email' => 'old@profile.test']);
    Queue::fake();

    $this->actingAs($user)
        ->patch('/settings/profile', validProfilePayload($user, ['email' => 'new@profile.test']))
        ->assertSessionHas('inertia.flash_data.toast.message', 'Profile updated. We sent a confirmation link to your new address.');

    $this->actingAs($user->fresh())
        ->patch('/settings/profile', validProfilePayload($user->fresh(), ['tagline' => 'Again']))
        ->assertSessionHas('inertia.flash_data.toast.message', 'Profile updated.');
});

it('sends no link and keeps the verification when the profile is saved without an address change', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    Queue::fake();

    $this->actingAs($user)
        ->patch('/settings/profile', validProfilePayload($user))
        ->assertRedirect();

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue()
        ->and(profileVerifyLinks())->toHaveCount(0);
});

it('treats a change of letter case alone as the same address: stored, still verified, no link', function (): void {
    $this->withBrand();
    $user = User::factory()->create(['email' => 'soul@profile.test']);
    Queue::fake();

    $this->actingAs($user)
        ->patch('/settings/profile', validProfilePayload($user, ['email' => 'Soul@profile.test']))
        ->assertRedirect()
        ->assertSessionHas('inertia.flash_data.toast.message', 'Profile updated.');

    $user->refresh();
    expect($user->email)->toBe('Soul@profile.test')
        ->and($user->hasVerifiedEmail())->toBeTrue()
        ->and(profileVerifyLinks())->toHaveCount(0);
    Queue::assertNotPushed(SendQueuedMessage::class);
});

it('lifts the undeliverable mark on a new address and sends exactly one link to it', function (): void {
    $this->withBrand();
    $user = User::factory()->undeliverable()->create(['email' => 'gone@profile.test']);
    Queue::fake();

    $this->actingAs($user)
        ->patch('/settings/profile', validProfilePayload($user, ['email' => 'fresh@profile.test']))
        ->assertRedirect();

    expect($user->fresh()->isEmailUndeliverable())->toBeFalse();

    $links = profileVerifyLinks();
    expect($links)->toHaveCount(1)
        ->and($links->first()->message->recipientEmail)->toBe('fresh@profile.test');
});
