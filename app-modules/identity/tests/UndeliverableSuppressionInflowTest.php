<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Identity\Models\User;
use Konventix\Identity\Profile\UndeliverableReason;
use Konventix\Messaging\Actions\AddSuppression;
use Konventix\Messaging\Actions\LiftSuppression;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Events\RecipientSuppressionAdded;
use Konventix\Messaging\Events\RecipientSuppressionLifted;
use Konventix\Messaging\Models\InboxNotification;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Models\Brand;

/**
 * #529: Messaging's suppression events are the inflow of the undeliverable
 * state. The events are fired directly (the payload is the contract), plus one
 * run through Messaging's real `AddSuppression` / `LiftSuppression`.
 * `inflow*` helper names are scoped to this file (.ai/rules/tests.md).
 *
 * @param  array<string, mixed>  $overrides
 */
function inflowAdded(string $brandId, ?string $email, array $overrides = []): RecipientSuppressionAdded
{
    return new RecipientSuppressionAdded(...array_merge([
        'suppressionId' => (string) Str::ulid(),
        'brandId' => $brandId,
        'recipientId' => null,
        'email' => $email,
        'channel' => 'mail',
        'reasonCode' => 'hard_bounce',
        'suppressedAt' => now()->toIso8601String(),
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $overrides
 */
function inflowLifted(string $brandId, ?string $email, array $overrides = []): RecipientSuppressionLifted
{
    return new RecipientSuppressionLifted(...array_merge([
        'suppressionId' => (string) Str::ulid(),
        'brandId' => $brandId,
        'recipientId' => null,
        'email' => $email,
        'channel' => 'mail',
        'liftedAt' => now()->toIso8601String(),
    ], $overrides));
}

function inflowNotices(User $user): int
{
    return InboxNotification::withoutBrandScope()
        ->where('recipient_id', $user->getKey())
        ->where('topic_key', 'identity.email-undeliverable')
        ->count();
}

// --- RecipientSuppressionAdded ---------------------------------------------

it('marks the account on a hard bounce of its address, clears the verification and leaves exactly one notice', function (): void {
    $brand = $this->withBrand();
    $user = identityProjectRecipient(User::factory()->create(['email' => 'gone@example.test']), (string) $brand->getKey());

    event(inflowAdded((string) $brand->getKey(), 'gone@example.test'));

    $user->refresh();
    expect($user->isEmailUndeliverable())->toBeTrue()
        ->and($user->email_undeliverable_reason)->toBe('hard_bounce')
        ->and($user->email_verified_at)->toBeNull()
        ->and($user->hasVerifiedEmail())->toBeFalse()
        ->and(inflowNotices($user))->toBe(1);

    // Another suppression row for the same address - a second brand's list,
    // an operator adding it twice - is a second event and not a second notice.
    $other = Brand::factory()->create();
    event(inflowAdded((string) $other->getKey(), 'gone@example.test'));

    expect(inflowNotices($user))->toBe(1);

    $entry = AuditLogEntry::query()->where('action', 'identity.email.marked-undeliverable')->sole();
    expect($entry->subject_id)->toBe($user->getKey())
        ->and($entry->actor_type)->toBe('system')
        ->and($entry->actor_id)->toBe('identity:mail-bounce')
        ->and($entry->context)->toBe(['reason_code' => 'hard_bounce']);
});

it('matches the address case-insensitively, in both directions', function (): void {
    $brand = $this->withBrand();
    $mixed = identityProjectRecipient(User::factory()->create(['email' => 'Erika.Muster@Example.test']), (string) $brand->getKey());
    $lower = identityProjectRecipient(User::factory()->create(['email' => 'hans@example.test']), (string) $brand->getKey());

    event(inflowAdded((string) $brand->getKey(), 'erika.muster@EXAMPLE.test'));
    event(inflowAdded((string) $brand->getKey(), ' HANS@example.test '));

    expect($mixed->fresh()->isEmailUndeliverable())->toBeTrue()
        ->and($lower->fresh()->isEmailUndeliverable())->toBeTrue();
});

it('ignores a suppression on a foreign address and on an address the account no longer has', function (): void {
    $brand = $this->withBrand();
    $user = identityProjectRecipient(User::factory()->create(['email' => 'new@example.test']), (string) $brand->getKey());

    event(inflowAdded((string) $brand->getKey(), 'someone-else@example.test'));
    // The old address: the account changed it after the bounce was recorded.
    event(inflowAdded((string) $brand->getKey(), 'old@example.test'));

    expect($user->fresh()->isEmailUndeliverable())->toBeFalse()
        ->and(inflowNotices($user))->toBe(0);
});

it('ignores a suppression that is not a hard bounce on the mail channel', function (array $overrides): void {
    $brand = $this->withBrand();
    $user = identityProjectRecipient(User::factory()->create(['email' => 'gone@example.test']), (string) $brand->getKey());

    event(inflowAdded((string) $brand->getKey(), 'gone@example.test', $overrides));

    expect($user->fresh()->isEmailUndeliverable())->toBeFalse()
        ->and(inflowNotices($user))->toBe(0);
})->with([
    'in-app channel' => [['channel' => 'in_app']],
    'push channel' => [['channel' => 'push']],
    'a complaint' => [['reasonCode' => 'complaint']],
    'a manual reason' => [['reasonCode' => 'operator']],
    'bound to a recipient, no address' => [['email' => null, 'recipientId' => '01JA00000000000000000000AA']],
]);

it('ignores accounts that are not active', function (string $state): void {
    $brand = $this->withBrand();
    $user = identityProjectRecipient(User::factory()->{$state}()->create(['email' => 'gone@example.test']), (string) $brand->getKey());

    event(inflowAdded((string) $brand->getKey(), 'gone@example.test'));

    expect($user->fresh()->isEmailUndeliverable())->toBeFalse();
})->with(['locked', 'merged']);

it('marks every active account that holds the address in another casing', function (): void {
    $brand = $this->withBrand();
    $first = identityProjectRecipient(User::factory()->create(['email' => 'Twin@example.test']), (string) $brand->getKey());
    $second = identityProjectRecipient(User::factory()->create(['email' => 'twin@example.test']), (string) $brand->getKey());

    event(inflowAdded((string) $brand->getKey(), 'twin@example.test'));

    expect($first->fresh()->isEmailUndeliverable())->toBeTrue()
        ->and($second->fresh()->isEmailUndeliverable())->toBeTrue();
});

// --- RecipientSuppressionLifted --------------------------------------------

it('lifts a hard-bounce mark when the suppression is lifted, but not an operator mark', function (): void {
    $brand = $this->withBrand();
    $bounced = User::factory()->undeliverable('hard_bounce')->create(['email' => 'bounced@example.test']);
    $marked = User::factory()->undeliverable('operator')->create(['email' => 'marked@example.test']);

    event(inflowLifted((string) $brand->getKey(), 'Bounced@Example.test'));
    event(inflowLifted((string) $brand->getKey(), 'marked@example.test'));

    expect($bounced->fresh()->isEmailUndeliverable())->toBeFalse()
        ->and($bounced->fresh()->email_undeliverable_reason)->toBeNull()
        ->and($marked->fresh()->isEmailUndeliverable())->toBeTrue()
        ->and($marked->fresh()->email_undeliverable_reason)->toBe('operator');

    $entry = AuditLogEntry::query()->where('action', 'identity.email.undeliverable-cleared')->sole();
    expect($entry->subject_id)->toBe($bounced->getKey())
        ->and($entry->actor_id)->toBe('identity:mail-bounce')
        ->and($entry->context)->toBe(['previous_reason_code' => 'hard_bounce']);
});

it('ignores a lift for another address, another channel or a recipient-bound suppression', function (array $email, array $overrides): void {
    $brand = $this->withBrand();
    $user = User::factory()->undeliverable('hard_bounce')->create(['email' => 'bounced@example.test']);

    event(inflowLifted((string) $brand->getKey(), $email[0], $overrides));

    expect($user->fresh()->isEmailUndeliverable())->toBeTrue();
})->with([
    'another address' => [['other@example.test'], []],
    'in-app channel' => [['bounced@example.test'], ['channel' => 'in_app']],
    'recipient-bound' => [[null], ['recipientId' => '01JA00000000000000000000AA']],
]);

it('lifts the mark of a locked account too, so it does not outlive the unlock', function (): void {
    $brand = $this->withBrand();
    $user = User::factory()->locked()->undeliverable('hard_bounce')->create(['email' => 'bounced@example.test']);

    event(inflowLifted((string) $brand->getKey(), 'bounced@example.test'));

    expect($user->fresh()->isEmailUndeliverable())->toBeFalse();
});

// --- through Messaging's real Actions --------------------------------------

it('does not fail Messaging\'s AddSuppression when Identity cannot mark the account', function (): void {
    $brand = $this->withBrand();
    $user = User::factory()->create(['email' => 'gone@example.test']);

    // Identity's side blows up; the operator's suppression must still stand.
    $this->app->bind(ActionDispatcher::class, fn () => throw new RuntimeException('identity down'));

    $suppression = app(AddSuppression::class)->handle((string) $brand->getKey(), Channel::Mail, 'gone@example.test', null, 'hard_bounce');

    expect($suppression->fresh())->not->toBeNull()
        ->and($user->fresh()->isEmailUndeliverable())->toBeFalse();
});

it('marks and unmarks through the real suppression Actions, and a re-add is a fresh transition', function (): void {
    $brand = $this->withBrand();
    $user = identityProjectRecipient(User::factory()->create(['email' => 'gone@example.test']), (string) $brand->getKey());

    // Entered by hand with the operator's casing, as the runbook does.
    $suppression = app(AddSuppression::class)->handle((string) $brand->getKey(), Channel::Mail, 'Gone@Example.test', null, 'hard_bounce');

    expect($user->fresh()->isEmailUndeliverable())->toBeTrue()
        ->and(inflowNotices($user))->toBe(1);

    app(LiftSuppression::class)->handle($suppression);

    expect($user->fresh()->isEmailUndeliverable())->toBeFalse();

    app(AddSuppression::class)->handle((string) $brand->getKey(), Channel::Mail, 'gone@example.test', null, 'hard_bounce');

    expect($user->fresh()->isEmailUndeliverable())->toBeTrue()
        ->and(inflowNotices($user))->toBe(2);
});

// --- Both bounce reasons (#562, D7) -----------------------------------------

it('marks the account for repeated soft bounces with that reason, one notice across both bounce reasons', function (): void {
    $brand = $this->withBrand();
    $user = identityProjectRecipient(User::factory()->create(['email' => 'soft@example.test']), (string) $brand->getKey());

    event(inflowAdded((string) $brand->getKey(), 'soft@example.test', ['reasonCode' => 'soft_bounce_repeated']));

    $user->refresh();
    expect($user->isEmailUndeliverable())->toBeTrue()
        ->and($user->email_undeliverable_reason)->toBe('soft_bounce_repeated')
        ->and(inflowNotices($user))->toBe(1);

    // A later hard bounce on the marked address is not a new transition (U7).
    event(inflowAdded((string) $brand->getKey(), 'soft@example.test'));

    expect($user->fresh()->email_undeliverable_reason)->toBe('soft_bounce_repeated')
        ->and(inflowNotices($user))->toBe(1);
});

it('clears a repeated-soft-bounce mark when the suppression is lifted', function (): void {
    $brand = $this->withBrand();
    $user = User::factory()->undeliverable('soft_bounce_repeated')->create(['email' => 'soft@example.test']);

    event(inflowLifted((string) $brand->getKey(), 'Soft@Example.test'));

    expect($user->fresh()->isEmailUndeliverable())->toBeFalse();

    $entry = AuditLogEntry::query()->where('action', 'identity.email.undeliverable-cleared')->sole();
    expect($entry->context)->toBe(['previous_reason_code' => 'soft_bounce_repeated']);
});

it('names exactly the two bounce reasons', function (): void {
    expect(UndeliverableReason::bounceReasonValues())->toBe(['hard_bounce', 'soft_bounce_repeated'])
        ->and(UndeliverableReason::bounceReason('operator'))->toBeNull()
        ->and(UndeliverableReason::bounceReason('complaint'))->toBeNull();
});
