<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Bounces\BounceMailboxes;
use Konventix\Messaging\Models\InboxNotification;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Messaging\Models\Suppression;
use Konventix\Platform\Models\Brand;

/**
 * #562 §13 end-to-end, across Messaging and Identity: a bounce collected
 * from the mailbox marks the account (#529), three soft bounces do too
 * (A9), and a lift on the Sperrliste clears either mark — never an
 * operator's. `bounceE2e*` helpers are scoped to this file.
 */
function bounceE2eNotices(User $user): int
{
    return InboxNotification::withoutBrandScope()
        ->where('recipient_id', $user->getKey())
        ->where('topic_key', 'identity.email-undeliverable')
        ->count();
}

function bounceE2eDeliver(MessageRecord $record, string $fixture): void
{
    messagingFakeInbox()->inbox(app(BounceMailboxes::class)->forSending(null) ?? throw new LogicException('no operator mailbox'))
        ->deliver(messagingBounceFixture($fixture, messagingBounceValues((string) $record->getKey(), (string) $record->recipient_email)));
}

function bounceE2eDelivery(Brand $brand, User $user): MessageRecord
{
    $record = messagingSentDelivery($brand, (string) $user->email);
    $record->forceFill(['recipient_id' => $user->getKey()])->save();

    return $record;
}

beforeEach(function (): void {
    messagingConfigureOperatorMailbox();
});

it('marks the account undeliverable from a collected hard bounce, with one notice', function (): void {
    $brand = $this->withBrand();
    $user = identityProjectRecipient(User::factory()->create(['email' => 'Erika@Example.test']), (string) $brand->getKey());
    bounceE2eDeliver(bounceE2eDelivery($brand, $user), 'rfc3464-postfix-5.1.1.eml');

    $this->artisan('messaging:collect-bounces')->assertSuccessful();

    $user->refresh();
    expect($user->isEmailUndeliverable())->toBeTrue()
        ->and($user->email_undeliverable_reason)->toBe('hard_bounce')
        ->and(bounceE2eNotices($user))->toBe(1)
        ->and(Suppression::withoutBrandScope()->sole()->email)->toBe('Erika@Example.test');
});

it('marks the account after three soft bounces within seven days, and not for one older than that', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-10 12:00:00', 'UTC'));
    $brand = $this->withBrand();
    $user = identityProjectRecipient(User::factory()->create(['email' => 'erika@example.test']), (string) $brand->getKey());
    $fake = messagingFakeInbox();
    $inbox = $fake->inbox(app(BounceMailboxes::class)->forSending(null) ?? throw new LogicException('no operator mailbox'));
    $softBounce = function (string $id, string $date) use ($brand, $user, $inbox): void {
        $record = bounceE2eDelivery($brand, $user);
        // Each bounce has its own Message-ID (D15 would otherwise read the
        // later ones as duplicates of the first) and its own date.
        $inbox->deliver(str_replace(
            ['20261026091503.4XyZ1@', 'Date: Mon, 26 Oct 2026 10:15:03 +0100 (CET)'],
            ["e2e-{$id}@", 'Date: '.$date],
            messagingBounceFixture('rfc3464-postfix-4.2.2-failed.eml', messagingBounceValues((string) $record->getKey(), 'erika@example.test')),
        ));
    };

    $softBounce('old', 'Sun, 01 Nov 2026 12:00:00 +0000');
    $softBounce('recent', 'Mon, 09 Nov 2026 12:00:00 +0000');
    $softBounce('today', 'Tue, 10 Nov 2026 10:00:00 +0000');
    $this->artisan('messaging:collect-bounces')->assertSuccessful();

    expect($user->fresh()->email_undeliverable_reason)->toBeNull()
        ->and(Suppression::withoutBrandScope()->count())->toBe(0);

    $softBounce('third', 'Tue, 10 Nov 2026 11:00:00 +0000');
    $this->artisan('messaging:collect-bounces')->assertSuccessful();

    expect($user->fresh()->email_undeliverable_reason)->toBe('soft_bounce_repeated')
        ->and(Suppression::withoutBrandScope()->sole()->reason_code)->toBe('soft_bounce_repeated');
});

it('clears a bounce mark when the suppression is lifted on the Sperrliste, and keeps an operator mark', function (string $reason, bool $cleared): void {
    $operator = instanceOperator();
    $operator->forceFill(['admin_host' => 'admin.bounce-e2e.test'])->save();
    $brand = Brand::factory()->for($operator)->create();
    $user = User::factory()->undeliverable($reason)->create(['email' => 'erika@example.test']);
    $suppression = Suppression::factory()->make(['email' => 'erika@example.test', 'reason_code' => 'hard_bounce']);
    $suppression->brand_id = $brand->getKey();
    $suppression->save();
    $admin = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.manage-suppression-list']);

    $this->actingAs($admin)
        ->post('http://admin.bounce-e2e.test/admin/suppressions/'.$suppression->getKey().'/lift')
        ->assertRedirect();

    expect($suppression->fresh()->lifted_at)->not->toBeNull()
        ->and($user->fresh()->isEmailUndeliverable())->toBe(! $cleared);
})->with([
    'hard bounce' => ['hard_bounce', true],
    'repeated soft bounces' => ['soft_bounce_repeated', true],
    'an operator mark' => ['operator', false],
]);
