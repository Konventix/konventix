<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Compliance\Actions\GrantConsent;
use Konventix\Compliance\Enums\LawfulBasis;
use Konventix\Compliance\Events\ConsentGranted;
use Konventix\Compliance\Legal\PolicySignupLegalTexts;
use Konventix\Compliance\Models\Consent;
use Konventix\Compliance\Models\Policy;
use Konventix\Compliance\Models\PolicyBinding;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Compliance\Support\OutstandingConsents;
use Konventix\Identity\Models\User;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Data\SignupLegalTextData;
use Konventix\Platform\Legal\SignupLegalTexts;
use Konventix\Platform\Models\Brand;

/*
 * #350 option A: signup agrees to the brand's required policy versions.
 * Platform declares `SignupLegalTexts`, Compliance answers it; these tests
 * pin Compliance's answer and the afterCommit dispatch of `GrantConsent`.
 *
 * Helper names prefixed `signupConsent*` — Pest helpers are process-global
 * across every module's test files (.ai/rules/tests.md).
 */

/**
 * A brand-owned policy under `$slug` with one published, effective,
 * consent-requiring version (overridable through `$attributes`).
 *
 * @param  array<string, mixed>  $attributes
 */
function signupConsentRequiredText(string $slug, array $attributes = []): PolicyVersion
{
    $policy = Policy::factory()->create(['slug' => $slug, 'name' => Str::headline($slug)]);

    return PolicyVersion::factory()->for($policy)->published()->create($attributes);
}

function signupConsentOperatorText(string $slug): PolicyVersion
{
    $policy = Policy::factory()->operatorWide()->create(['slug' => $slug, 'name' => 'Operator '.Str::headline($slug)]);

    return PolicyVersion::factory()->for($policy)->operatorWide()->published()->create();
}

it('lists the brand\'s required published versions for signup, the brand\'s own text shadowing the operator\'s under the same slug', function (): void {
    $this->withBrand();
    $ownPrivacy = signupConsentRequiredText('privacy');
    signupConsentOperatorText('privacy');
    $operatorTerms = signupConsentOperatorText('terms');

    $required = app(SignupLegalTexts::class)->required();

    expect($required)->toHaveCount(2)
        ->and($required)->each->toBeInstanceOf(SignupLegalTextData::class);

    $byId = collect($required)->keyBy('id');

    expect($byId->keys()->sort()->values()->all())->toBe(collect([$ownPrivacy->id, $operatorTerms->id])->sort()->values()->all())
        ->and($byId[$ownPrivacy->id]->slug)->toBe('privacy')
        ->and($byId[$ownPrivacy->id]->name)->toBe('Privacy')
        ->and($byId[$ownPrivacy->id]->url)->toBe('/policies/privacy')
        ->and($byId[$operatorTerms->id]->slug)->toBe('terms')
        ->and($byId[$operatorTerms->id]->name)->toBe('Operator Terms')
        ->and($byId[$operatorTerms->id]->url)->toBe('/policies/terms');
});

it('leaves drafts, versions not yet effective and information-only texts off the signup list', function (): void {
    $this->withBrand();
    PolicyVersion::factory()->for(Policy::factory()->create(['slug' => 'drafted']))->create();
    signupConsentRequiredText('upcoming', ['effective_at' => now()->addDay()]);
    signupConsentRequiredText('information', ['requires_consent' => false]);

    expect(app(SignupLegalTexts::class)->required())->toBe([]);
});

it('lists nothing and records nothing when no brand is resolved', function (): void {
    $this->withBrand();
    $version = signupConsentRequiredText('terms');

    app(BrandContext::class)->forget();

    $texts = app(SignupLegalTexts::class);

    expect($texts->required())->toBe([])
        ->and($texts->recordAgreement((string) Str::ulid(), [$version->id]))->toBe(0);
});

it('records agreement to exactly the required versions that were ticked, with capture context signup', function (): void {
    $brand = $this->withBrand();
    $this->freezeSecond();
    $a = signupConsentRequiredText('terms');
    $b = signupConsentRequiredText('privacy');
    $d = PolicyVersion::factory()->for(Policy::factory()->create(['slug' => 'drafted']))->create();
    $subject = (string) Str::ulid();

    $written = app(SignupLegalTexts::class)->recordAgreement($subject, [$a->id, $d->id, (string) Str::ulid()]);

    expect($written)->toBe(1)
        ->and(Consent::query()->where('subject_id', $subject)->count())->toBe(1);

    $consent = Consent::query()->where('subject_id', $subject)->sole();

    expect($consent->policy_version_id)->toBe($a->id)
        ->and($consent->capture_context)->toBe('signup')
        ->and($consent->capture_context)->toBe(PolicySignupLegalTexts::CAPTURE_CONTEXT)
        ->and($consent->brand_id)->toBe($brand->id)
        ->and($consent->granted_at->equalTo(now()))->toBeTrue()
        ->and(Consent::query()->whereIn('policy_version_id', [$b->id, $d->id])->exists())->toBeFalse();
});

it('writes nothing twice when agreement is recorded again', function (): void {
    $this->withBrand();
    $a = signupConsentRequiredText('terms');
    $subject = (string) Str::ulid();
    $texts = app(SignupLegalTexts::class);

    expect($texts->recordAgreement($subject, [$a->id]))->toBe(1)
        ->and($texts->recordAgreement($subject, [$a->id]))->toBe(0)
        ->and(Consent::query()->where('subject_id', $subject)->count())->toBe(1);
});

it('does not announce a consent whose surrounding transaction rolls back', function (): void {
    $this->withBrand();
    $version = signupConsentRequiredText('terms');

    Event::fake([ConsentGranted::class]);

    try {
        DB::transaction(function () use ($version): void {
            app(GrantConsent::class)((string) Str::ulid(), $version, 'signup');

            throw new RuntimeException('rollback');
        });
    } catch (RuntimeException) {
    }

    Event::assertNotDispatched(ConsentGranted::class);
    expect(Consent::count())->toBe(0);
});

it('binds Compliance\'s answer over Platform\'s empty default', function (): void {
    expect(app(SignupLegalTexts::class))->toBeInstanceOf(PolicySignupLegalTexts::class);
});

/*
 * #380: a bound text is for the act it binds to (ADR-0066, D-CPL-03). Signup
 * and the login gate carry a brand-only context, which a bound policy can
 * never match, so those gates must not demand it.
 */
it('does not ask for a provider-bound text at signup, but keeps asking for an unbound one', function (): void {
    $this->withBrand();
    $unbound = signupConsentRequiredText('privacy');
    $bound = signupConsentRequiredText('stripe-addendum');
    PolicyBinding::factory()->for($bound->policy, 'policy')->toSettlementProvider('stripe')->create();

    $ids = app(OutstandingConsents::class)->requiredForSignup()->pluck('id')->all();

    expect($ids)->toBe([$unbound->id]);
});

it('leaves a bound text out of the login and route gates, and an unbound one in', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $bound = signupConsentRequiredText('terms', ['lawful_basis' => LawfulBasis::Contract]);
    PolicyBinding::factory()->for($bound->policy, 'policy')->toSettlementProvider('stripe')->create();

    $outstanding = app(OutstandingConsents::class);

    expect($outstanding->subjectHasOutstanding($user->getKey()))->toBeFalse()
        ->and($outstanding->subjectHasOutstandingContract($user->getKey()))->toBeFalse()
        ->and($outstanding->forSubject($user->getKey()))->toHaveCount(0);

    // No special case for `terms`: unbound, it is asked at signup again.
    // Per model: the cache is invalidated by Eloquent events (0.24.2 B9).
    $bound->policy->bindings()->get()->each->delete();

    expect($outstanding->subjectHasOutstanding($user->getKey()))->toBeTrue()
        ->and($outstanding->subjectHasOutstandingContract($user->getKey()))->toBeTrue()
        ->and($outstanding->requiredForSignup()->pluck('id')->all())->toBe([$bound->id]);
});

it('excludes an operator-wide bound text, but counts a text bound only for another brand as unbound', function (): void {
    $otherBrand = Brand::factory()->create();
    $this->withBrand();

    $operatorBound = signupConsentOperatorText('house-rules');
    PolicyBinding::factory()->state(['policy_id' => $operatorBound->policy_id])->operatorWide()->toEvent((string) Str::ulid())->create();

    $elsewhereBound = signupConsentOperatorText('privacy');
    PolicyBinding::factory()->state(['policy_id' => $elsewhereBound->policy_id])->toEvent((string) Str::ulid())->create([
        'brand_id' => $otherBrand->getKey(),
    ]);

    expect(app(OutstandingConsents::class)->requiredForSignup()->pluck('id')->all())->toBe([$elsewhereBound->id]);
});
