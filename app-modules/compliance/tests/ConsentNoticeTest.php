<?php

declare(strict_types=1);

use Illuminate\Auth\Events\Login;
use Illuminate\Http\Request;
use Illuminate\Session\Store;
use Konventix\Compliance\Enums\LawfulBasis;
use Konventix\Compliance\Listeners\FlagOutstandingContractConsent;
use Konventix\Compliance\Models\Consent;
use Konventix\Compliance\Models\Policy;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Compliance\Support\OutstandingConsents;
use Konventix\Identity\Models\User;

/**
 * The non-blocking notice after login for outstanding consent-based texts
 * (GitLab #380, operator decision of 11.10.2026): a flag on the session,
 * shared to Inertia while it is set, cleared by dismissing or agreeing.
 */
function consentNoticeSession(): Store
{
    $store = app(Store::class);
    $store->start();
    app(Request::class)->setLaravelSession($store);

    return $store;
}

function consentNoticeVersion(LawfulBasis $basis): PolicyVersion
{
    $policy = Policy::factory()->operatorWide()->create(['slug' => 'privacy', 'name' => 'Operator Privacy']);

    return PolicyVersion::factory()->for($policy)->operatorWide()->published()->create([
        'requires_consent' => true,
        'lawful_basis' => $basis,
    ]);
}

it('flags an outstanding consent-based operator-wide text at login', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    consentNoticeVersion(LawfulBasis::Consent);

    $session = consentNoticeSession();
    event(new Login('web', $user, false));

    expect($session->get(FlagOutstandingContractConsent::NOTICE_SESSION_KEY))->toBe([
        'titles' => ['Operator Privacy'],
        'url' => route('policies.required', absolute: false),
    ])->and($session->has(FlagOutstandingContractConsent::SESSION_KEY))->toBeFalse();
});

it('leaves no notice when nothing is outstanding', function (): void {
    $this->withBrand();
    $user = User::factory()->create();

    $session = consentNoticeSession();
    $session->put(FlagOutstandingContractConsent::NOTICE_SESSION_KEY, ['titles' => ['Stale'], 'url' => '/x']);
    event(new Login('web', $user, false));

    expect($session->has(FlagOutstandingContractConsent::NOTICE_SESSION_KEY))->toBeFalse();
});

it('still redirects for a contract text and leaves no notice for it', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    consentNoticeVersion(LawfulBasis::Contract);

    $session = consentNoticeSession();
    event(new Login('web', $user, false));

    expect($session->get(FlagOutstandingContractConsent::SESSION_KEY))->toBe(route('policies.required', absolute: false))
        ->and($session->has(FlagOutstandingContractConsent::NOTICE_SESSION_KEY))->toBeFalse();
});

it('shares the notice to Inertia only while the flag is set', function (): void {
    $this->withBrand();
    $user = User::factory()->create();

    $notice = ['titles' => ['Operator Privacy'], 'url' => '/policies-required'];

    $this->actingAs($user)
        ->withSession([FlagOutstandingContractConsent::NOTICE_SESSION_KEY => $notice])
        ->get('http://localhost/settings/privacy')
        ->assertInertia(fn ($page) => $page->where('consentNotice', $notice));
});

it('shares no notice without the flag', function (): void {
    $this->withBrand();

    $this->actingAs(User::factory()->create())
        ->get('http://localhost/settings/privacy')
        ->assertInertia(fn ($page) => $page->where('consentNotice', null));
});

it('clears the notice when it is dismissed, without recording a consent', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $version = consentNoticeVersion(LawfulBasis::Consent);

    $this->actingAs($user)
        ->withSession([FlagOutstandingContractConsent::NOTICE_SESSION_KEY => ['titles' => ['x'], 'url' => '/y']])
        ->post('http://localhost/consents/notice/dismiss')
        ->assertRedirect()
        ->assertSessionMissing(FlagOutstandingContractConsent::NOTICE_SESSION_KEY);

    expect(app(OutstandingConsents::class)->subjectHasOutstanding($user->getKey()))->toBeTrue()
        ->and(Consent::query()->count())->toBe(0);
});

it('clears the notice when consent is given', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $version = consentNoticeVersion(LawfulBasis::Consent);

    $this->actingAs($user)
        ->withSession([FlagOutstandingContractConsent::NOTICE_SESSION_KEY => ['titles' => ['x'], 'url' => '/y']])
        ->post('http://localhost/consents', ['versionIds' => [$version->id]])
        ->assertSessionMissing(FlagOutstandingContractConsent::NOTICE_SESSION_KEY);
});

it('clears the notice when the required page finds nothing outstanding', function (): void {
    $this->withBrand();
    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession([FlagOutstandingContractConsent::NOTICE_SESSION_KEY => ['titles' => ['x'], 'url' => '/y']])
        ->get('http://localhost/policies-required')
        ->assertRedirect()
        ->assertSessionMissing(FlagOutstandingContractConsent::NOTICE_SESSION_KEY);
});

it('carries the notice through a real login to the next page', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    consentNoticeVersion(LawfulBasis::Consent);

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertSessionHas(FlagOutstandingContractConsent::NOTICE_SESSION_KEY, [
            'titles' => ['Operator Privacy'],
            'url' => route('policies.required', absolute: false),
        ]);

    $this->get('http://localhost/settings/privacy')
        ->assertInertia(fn ($page) => $page->where('consentNotice.titles', ['Operator Privacy']));
});
