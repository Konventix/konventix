<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Konventix\Compliance\Actions\ConfirmSubjectRequestVerification;
use Konventix\Compliance\Actions\GrantConsent;
use Konventix\Compliance\Actions\OpenSubjectRequest;
use Konventix\Compliance\Actions\RecordModuleResponse;
use Konventix\Compliance\Actions\RedeemArchiveToken;
use Konventix\Compliance\Actions\RequestSubjectRequestVerification;
use Konventix\Compliance\Actions\WithdrawConsent;
use Konventix\Compliance\Enums\DataSubjectRequestType;
use Konventix\Compliance\Enums\ModuleResponseState;
use Konventix\Compliance\Events\ConsentGranted;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Compliance\Models\Consent;
use Konventix\Compliance\Models\DataSubjectRequest;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Compliance\Queries\MyConsentsQuery;
use Konventix\Compliance\Queries\MySubjectRequestsQuery;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;

/**
 * Step-5 R53/R62: a person grants, withdraws and requests only for
 * themselves; the public request flow, the archive token and the module
 * responses run as named system actors.
 */
it('refuses a person granting, withdrawing or requesting for somebody else', function (string $action, Closure $arguments): void {
    $this->withBrand();
    $victim = User::factory()->create();

    complianceAssertDenied($action, ...$arguments($victim));
})->with([
    'grant' => [GrantConsent::class, fn (User $victim): array => [(string) $victim->getKey(), PolicyVersion::factory()->create(), 'consent_form']],
    'withdraw' => [WithdrawConsent::class, fn (User $victim): array => [Consent::factory()->create(['subject_id' => $victim->getKey()])]],
    'open a request' => [OpenSubjectRequest::class, fn (User $victim): array => [SubjectRef::forUser((string) $victim->getKey()), DataSubjectRequestType::Export]],
]);

it('refuses the system-only Actions to a person', function (string $action, Closure $arguments): void {
    complianceAssertDenied($action, ...$arguments());
})->with([
    'module response' => [RecordModuleResponse::class, fn (): array => [DataSubjectRequest::factory()->create(), 'identity', ModuleResponseState::Completed]],
    'request verification' => [RequestSubjectRequestVerification::class, fn (): array => ['a@example.test', DataSubjectRequestType::Export, null]],
    'confirm verification' => [ConfirmSubjectRequestVerification::class, fn (): array => ['token']],
    'redeem archive token' => [RedeemArchiveToken::class, fn (): array => ['token']],
]);

it('lets a person grant for themselves', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $this->actingAs($user);

    $consent = app(ActionDispatcher::class)->dispatch(GrantConsent::class, (string) $user->getKey(), PolicyVersion::factory()->create(), 'consent_form');

    expect($consent->subject_id)->toBe((string) $user->getKey());
});

it('reads only the person\'s own consents and requests', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $mine = Consent::factory()->create(['subject_id' => $user->getKey()]);
    Consent::factory()->create();
    $myRequest = DataSubjectRequest::factory()->create(['subject_id' => $user->getKey()]);
    DataSubjectRequest::factory()->create();
    $this->actingAs($user);

    expect(app(ActionDispatcher::class)->query(MyConsentsQuery::class)->pluck('id')->all())->toBe([$mine->getKey()])
        ->and(app(ActionDispatcher::class)->query(MySubjectRequestsQuery::class)->pluck('id')->all())->toBe([$myRequest->getKey()]);
});

it('answers 404 for another person\'s consent and data-request download', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $foreignConsent = Consent::factory()->create();
    $foreignRequest = DataSubjectRequest::factory()->create();

    $this->actingAs($user)->delete("http://localhost/consents/{$foreignConsent->getKey()}")->assertNotFound();
    $this->actingAs($user)->get("http://localhost/data-requests/{$foreignRequest->getKey()}/download")->assertNotFound();
});

it('records the sign-up agreement under compliance:signup-agreement', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $version = PolicyVersion::factory()->create();
    $actors = [];
    Event::listen(ConsentGranted::class, function () use (&$actors): void {
        $actors[] = app(ActorContext::class)->current()?->id;
    });

    app(ActionDispatcher::class)->as(Actor::system('compliance:signup-agreement'))
        ->dispatch(GrantConsent::class, (string) $user->getKey(), $version, 'signup');

    expect($actors)->toBe(['compliance:signup-agreement']);
});
