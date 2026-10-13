<?php

declare(strict_types=1);

use Illuminate\Auth\Events\Login;
use Illuminate\Http\Request;
use Illuminate\Session\Store;
use Konventix\Compliance\Enums\LawfulBasis;
use Konventix\Compliance\Enums\PolicyVersionState;
use Konventix\Compliance\Listeners\FlagOutstandingContractConsent;
use Konventix\Compliance\Models\Consent;
use Konventix\Compliance\Models\Policy;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Compliance\Support\OutstandingConsents;
use Konventix\Identity\Models\User;
use Konventix\Platform\Caching\RequestMemo;
use Konventix\Platform\Slots\SlotRegistry;

/**
 * The narrower question the login and checkout gates ask (GitLab #205):
 * not "does this subject owe any agreement" but "does this subject owe one
 * to a text that is the contract itself" (`LawfulBasis::Contract`).
 *
 * A contract text is what the sale rests on, so a new version of one has to
 * be put in front of the person again — exactly once, at the next login or
 * the next checkout, whichever comes first.
 */
/**
 * The listener reads the session off the *request*, the way it does in a
 * real login — `startSession()` alone only starts the store, and the bound
 * Request would still report `hasSession()` false.
 */
function contractReconsentSession(): Store
{
    $store = app(Store::class);
    $store->start();
    app(Request::class)->setLaravelSession($store);

    return $store;
}

it('reports an unagreed published contract version as outstanding', function (): void {
    $this->withBrand();
    $user = User::factory()->create();

    PolicyVersion::factory()->for(Policy::factory()->terms())->published()->create([
        'requires_consent' => true,
        'lawful_basis' => LawfulBasis::Contract,
    ]);

    expect(app(OutstandingConsents::class)->subjectHasOutstandingContract($user->getKey()))->toBeTrue();
});

it('leaves a consent-based required text to the ordinary gate', function (): void {
    $this->withBrand();
    $user = User::factory()->create();

    PolicyVersion::factory()->for(Policy::factory()->photoConsent())->published()->create([
        'requires_consent' => true,
        'lawful_basis' => LawfulBasis::Consent,
    ]);

    $outstanding = app(OutstandingConsents::class);

    expect($outstanding->subjectHasOutstanding($user->getKey()))->toBeTrue()
        ->and($outstanding->subjectHasOutstandingContract($user->getKey()))->toBeFalse();
});

it('ignores a contract text nobody must agree to, and one whose effective date has not arrived', function (): void {
    $this->withBrand();
    $user = User::factory()->create();

    PolicyVersion::factory()->for(Policy::factory()->create(['slug' => 'house-rules']))->published()->create([
        'requires_consent' => false,
        'lawful_basis' => LawfulBasis::Contract,
    ]);

    PolicyVersion::factory()->for(Policy::factory()->terms())->published()->create([
        'requires_consent' => true,
        'lawful_basis' => LawfulBasis::Contract,
        'effective_at' => now()->addWeek(),
    ]);

    expect(app(OutstandingConsents::class)->subjectHasOutstandingContract($user->getKey()))->toBeFalse();
});

it('asks once per version: agreeing clears it, and a newly published version raises it again', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $policy = Policy::factory()->terms()->create();

    $first = PolicyVersion::factory()->for($policy)->published()->create([
        'version' => 'terms-v1',
        'requires_consent' => true,
        'lawful_basis' => LawfulBasis::Contract,
    ]);

    $outstanding = app(OutstandingConsents::class);

    expect($outstanding->subjectHasOutstandingContract($user->getKey()))->toBeTrue();

    Consent::factory()->for($first, 'policyVersion')->create(['subject_id' => $user->getKey()]);

    expect($outstanding->subjectHasOutstandingContract($user->getKey()))->toBeFalse();

    // A new version supersedes the old one; consent is recorded per version
    // id, so the agreement on `terms-v1` says nothing about `terms-v2`.
    $first->forceFill(['state' => PolicyVersionState::Superseded])->save();

    $second = PolicyVersion::factory()->for($policy)->published()->create([
        'version' => 'terms-v2',
        'requires_consent' => true,
        'lawful_basis' => LawfulBasis::Contract,
    ]);

    expect($outstanding->subjectHasOutstandingContract($user->getKey()))->toBeTrue();

    Consent::factory()->for($second, 'policyVersion')->create(['subject_id' => $user->getKey()]);

    expect($outstanding->subjectHasOutstandingContract($user->getKey()))->toBeFalse();
});

it('raises a withdrawn agreement to a contract text again', function (): void {
    $this->withBrand();
    $user = User::factory()->create();

    $version = PolicyVersion::factory()->for(Policy::factory()->terms())->published()->create([
        'requires_consent' => true,
        'lawful_basis' => LawfulBasis::Contract,
    ]);

    Consent::factory()->for($version, 'policyVersion')->create([
        'subject_id' => $user->getKey(),
        'withdrawn_at' => now(),
    ]);

    expect(app(OutstandingConsents::class)->subjectHasOutstandingContract($user->getKey()))->toBeTrue();
});

/**
 * How Commerce learns about it without ever reading a policy row (ADR-0004):
 * the existing `checkout.consent` contribution answers with a URL, the same
 * way it already answers whether a declaration is required at all.
 */
it('puts the consent screen on the checkout slot when a contract text is outstanding, and nothing there otherwise', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $this->actingAs($user);

    $version = PolicyVersion::factory()->for(Policy::factory()->terms())->published()->create([
        'requires_consent' => true,
        'lawful_basis' => LawfulBasis::Contract,
    ]);

    $props = fn (): array => app(SlotRegistry::class)->for('checkout.consent')->first()['props'];

    expect($props()['outstandingUrl'])->toBe(route('policies.required', absolute: false));

    Consent::factory()->for($version, 'policyVersion')->create(['subject_id' => $user->getKey()]);
    // The slot's props are remembered for the rest of the request; the consent
    // was recorded after the first read, so drop what that read remembered.
    app(RequestMemo::class)->forgetPrefix('slots:');

    expect($props()['outstandingUrl'])->toBeNull();
});

/**
 * ADR-0004: the login gate's question is Compliance's, and the answer
 * crosses to Identity as one documented session key and nothing else.
 * Identity spells that key out by hand — importing the constant would be
 * the cross-module dependency `tests/Unit/ArchitectureTest.php` forbids —
 * so this test pins the string as well as the behaviour.
 */
it('leaves the consent screen in the session when a login still owes a contract text', function (): void {
    $this->withBrand();
    $user = User::factory()->create();

    PolicyVersion::factory()->for(Policy::factory()->terms())->published()->create([
        'requires_consent' => true,
        'lawful_basis' => LawfulBasis::Contract,
    ]);

    $session = contractReconsentSession();
    event(new Login('web', $user, false));

    expect(FlagOutstandingContractConsent::SESSION_KEY)->toBe('compliance.consent_redirect')
        ->and($session->get(FlagOutstandingContractConsent::SESSION_KEY))
        ->toBe(route('policies.required', absolute: false));
});

it('clears a stale consent redirect when nothing is outstanding any more', function (): void {
    $this->withBrand();
    $user = User::factory()->create();

    $version = PolicyVersion::factory()->for(Policy::factory()->terms())->published()->create([
        'requires_consent' => true,
        'lawful_basis' => LawfulBasis::Contract,
    ]);
    Consent::factory()->for($version, 'policyVersion')->create(['subject_id' => $user->getKey()]);

    // A remembered-cookie sign-in fires `Login` too, so the key has to be
    // rewritten from scratch every time rather than only ever added.
    $session = contractReconsentSession();
    $session->put(FlagOutstandingContractConsent::SESSION_KEY, '/policies-required');

    event(new Login('web', $user, false));

    expect($session->has(FlagOutstandingContractConsent::SESSION_KEY))->toBeFalse();
});

/*
 * #380 follow-up (acceptance on staging, 02.10.2026): an operator-wide text
 * whose new version is published and effective is outstanding for an account
 * that agreed to the previous one — but only a CONTRACT-based text puts the
 * consent screen into the login redirect. A consent-based one (the staging
 * `privacy` v2 was `consent`) is left to the `require-consent` route gate,
 * by design (see FlagOutstandingContractConsent).
 */
it('re-raises an operator-wide text after a new version, at login only when it is contract-based', function (LawfulBasis $basis, bool $loginFlag): void {
    $this->withBrand();
    $user = User::factory()->create();

    $policy = Policy::factory()->operatorWide()->create(['slug' => 'privacy', 'name' => 'Operator Privacy']);
    $v1 = PolicyVersion::factory()->for($policy)->operatorWide()->published()->create([
        'requires_consent' => true,
        'lawful_basis' => $basis,
    ]);
    Consent::factory()->for($v1, 'policyVersion')->create(['subject_id' => $user->getKey()]);

    $outstanding = app(OutstandingConsents::class);
    expect($outstanding->subjectHasOutstanding($user->getKey()))->toBeFalse();

    $v1->forceFill(['state' => PolicyVersionState::Superseded])->save();
    PolicyVersion::factory()->for($policy)->operatorWide()->published()->create([
        'requires_consent' => true,
        'lawful_basis' => $basis,
    ]);

    $session = contractReconsentSession();
    event(new Login('web', $user, false));

    expect($outstanding->subjectHasOutstanding($user->getKey()))->toBeTrue()
        ->and($session->has(FlagOutstandingContractConsent::SESSION_KEY))->toBe($loginFlag);
})->with([
    'contract' => [LawfulBasis::Contract, true],
    'consent' => [LawfulBasis::Consent, false],
]);
