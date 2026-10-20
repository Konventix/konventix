<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Konventix\Messaging\Actions\AddSuppression;
use Konventix\Messaging\Bounces\BounceMailbox;
use Konventix\Messaging\Bounces\BounceMailboxes;
use Konventix\Messaging\Events\MessageBounced;
use Konventix\Messaging\Events\RecipientSuppressionAdded;
use Konventix\Messaging\Models\BrandMailSettings;
use Konventix\Messaging\Models\MailBounce;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Messaging\Models\Suppression;
use Konventix\Platform\Models\Brand;
use Prometheus\CollectorRegistry;
use Prometheus\RenderTextFormat;

/**
 * #562 §7.2 / §10.1: `messaging:collect-bounces` over the in-memory inbox.
 * `collectBounces*` helpers are scoped to this file.
 */
function collectBouncesOperator(): BounceMailbox
{
    messagingConfigureOperatorMailbox();

    return app(BounceMailboxes::class)->forSending(null) ?? throw new LogicException('operator mailbox incomplete');
}

function collectBouncesRaw(string $fixture, MessageRecord $record): string
{
    return messagingBounceFixture($fixture, messagingBounceValues((string) $record->getKey(), (string) $record->recipient_email));
}

function collectBouncesCounters(): string
{
    return (new RenderTextFormat)->render(app(CollectorRegistry::class)->getMetricFamilySamples());
}

function collectBouncesScrape(): string
{
    refreshGaugeSnapshots();
    config()->set('health.endpoint_secret', 'metrics-test-secret');

    return test()->withHeader('Authorization', 'Bearer metrics-test-secret')->get('/metrics')->assertOk()->getContent();
}

it('records a hard bounce, suppresses, announces and files the mail under Processed', function (): void {
    Event::fake([RecipientSuppressionAdded::class, MessageBounced::class]);
    $fake = messagingFakeInbox();
    $mailbox = collectBouncesOperator();
    $record = messagingSentDelivery(Brand::factory()->create(['slug' => 'cb-hard']));
    $uid = $fake->inbox($mailbox)->deliver(collectBouncesRaw('rfc3464-postfix-5.1.1.eml', $record));

    $this->artisan('messaging:collect-bounces')->assertSuccessful();

    $inbox = $fake->inbox($mailbox);
    expect($inbox->created)->toBe(['Processed', 'Unrecognised'])
        ->and($inbox->moves)->toBe([['uid' => $uid, 'folder' => 'Processed']])
        ->and($inbox->closed)->toBeTrue()
        ->and(MailBounce::withoutBrandScope()->sole()->mailbox)->toBe('operator')
        ->and(Suppression::withoutBrandScope()->sole()->reason_code)->toBe('hard_bounce')
        ->and(collectBouncesCounters())->toContain('konventix_mail_bounce_messages_total{mailbox="operator",outcome="recorded"} 1');
    Event::assertDispatched(RecipientSuppressionAdded::class);
    Event::assertDispatched(MessageBounced::class);
});

it('files everything that is not an attributable bounce, and records nothing', function (): void {
    $fake = messagingFakeInbox();
    $mailbox = collectBouncesOperator();
    $record = messagingSentDelivery(Brand::factory()->create());
    $inbox = $fake->inbox($mailbox);
    $ignored = $inbox->deliver(collectBouncesRaw('auto-reply-rfc3834.eml', $record));
    $human = $inbox->deliver(collectBouncesRaw('human-reply.eml', $record));
    $forged = $inbox->deliver(collectBouncesRaw('verp-forged-signature.eml', $record));
    $malformed = $inbox->deliver(collectBouncesRaw('malformed-mime.eml', $record));
    $huge = $inbox->deliver('x', size: 3 * 1024 * 1024);

    $this->artisan('messaging:collect-bounces')->assertSuccessful();

    expect($inbox->uidsIn('Processed'))->toBe([$ignored])
        ->and($inbox->uidsIn('Unrecognised'))->toBe([$human, $forged, $malformed, $huge])
        ->and($inbox->uidsIn('INBOX'))->toBe([])
        ->and(MailBounce::withoutBrandScope()->count())->toBe(0)
        ->and(collectBouncesCounters())
        ->toContain('outcome="ignored"} 1')
        ->toContain('outcome="unrecognised"} 1')
        ->toContain('outcome="unattributed"} 1')
        ->toContain('outcome="malformed"} 1')
        ->toContain('outcome="oversized"} 1');
});

it('keeps collecting the other mailboxes when one fails, counts the failure and exits non-zero', function (string $reason): void {
    Log::spy();
    $fake = messagingFakeInbox();
    $operator = collectBouncesOperator();
    $brand = Brand::factory()->create(['slug' => 'cb-own']);
    $settings = BrandMailSettings::factory()->create(['brand_id' => $brand->getKey(), 'transport' => ['transport' => 'array'], 'bounce' => messagingBrandBounce()]);
    $brandMailbox = app(BounceMailboxes::class)->forBrand($settings) ?? throw new LogicException('brand mailbox incomplete');
    $fake->failOpen($operator, $reason);
    $uid = $fake->inbox($brandMailbox)->deliver(collectBouncesRaw('rfc3464-postfix-5.1.1.eml', messagingSentDelivery($brand)));

    $this->artisan('messaging:collect-bounces')->assertFailed();

    expect($fake->inbox($brandMailbox)->uidsIn('Processed'))->toBe([$uid])
        ->and(MailBounce::withoutBrandScope()->sole()->mailbox)->toBe('brand')
        ->and(collectBouncesCounters())->toContain('konventix_mail_bounce_collector_failures_total{mailbox="operator",reason="'.$reason.'"} 1');
    Log::shouldHaveReceived('warning')->with('messaging.bounces.mailbox-failed', ['mailbox' => 'operator', 'reason' => $reason]);
})->with(['connect', 'auth', 'folder']);

it('takes at most the per-run cap, oldest first', function (): void {
    config(['messaging.bounces.per_run' => 2]);
    $fake = messagingFakeInbox();
    $mailbox = collectBouncesOperator();
    $inbox = $fake->inbox($mailbox);
    $first = $inbox->deliver('From: someone@example.test');
    $second = $inbox->deliver('From: someone@example.test');
    $third = $inbox->deliver('From: someone@example.test');

    $this->artisan('messaging:collect-bounces')->assertSuccessful();

    expect($inbox->uidsIn('Unrecognised'))->toBe([$first, $second])
        ->and($inbox->uidsIn('INBOX'))->toBe([$third]);
});

it('stops taking mail when the run budget is spent', function (): void {
    config(['messaging.bounces.run_budget_seconds' => 60]);
    $fake = messagingFakeInbox();
    $mailbox = collectBouncesOperator();
    $inbox = $fake->inbox($mailbox);
    $inbox->onRaw = fn () => $this->travel(2)->minutes();
    $first = $inbox->deliver('From: someone@example.test');
    $second = $inbox->deliver('From: someone@example.test');

    $this->artisan('messaging:collect-bounces')->assertSuccessful();

    expect($inbox->uidsIn('Unrecognised'))->toBe([$first])
        ->and($inbox->uidsIn('INBOX'))->toBe([$second]);
});

it('loses nothing when a move fails, and the next run files it as a duplicate', function (): void {
    $fake = messagingFakeInbox();
    $mailbox = collectBouncesOperator();
    $record = messagingSentDelivery(Brand::factory()->create());
    $inbox = $fake->inbox($mailbox);
    $uid = $inbox->deliver(collectBouncesRaw('rfc3464-postfix-4.2.2-failed.eml', $record));
    $inbox->failMovesWith = 'move';

    $this->artisan('messaging:collect-bounces')->assertFailed();

    expect($inbox->uidsIn('INBOX'))->toBe([$uid])
        ->and(collectBouncesCounters())->toContain('konventix_mail_bounce_collector_failures_total{mailbox="operator",reason="move"} 1');

    $inbox->failMovesWith = null;
    $this->artisan('messaging:collect-bounces')->assertSuccessful();

    expect($inbox->uidsIn('Processed'))->toBe([$uid])
        ->and(MailBounce::withoutBrandScope()->count())->toBe(1)
        ->and(collectBouncesCounters())->toContain('outcome="duplicate"} 1');
});

it('leaves a mail whose suppression failed in the folder and adds the suppression on the next run', function (): void {
    Log::spy();
    $fake = messagingFakeInbox();
    $mailbox = collectBouncesOperator();
    $record = messagingSentDelivery(Brand::factory()->create());
    $inbox = $fake->inbox($mailbox);
    $uid = $inbox->deliver(collectBouncesRaw('rfc3464-postfix-5.1.1.eml', $record), internalDate: now()->toImmutable());
    $this->app->bind(AddSuppression::class, fn () => throw new RuntimeException('suppression list down'));

    $this->artisan('messaging:collect-bounces')->assertSuccessful();

    expect($inbox->uidsIn('INBOX'))->toBe([$uid])
        ->and(MailBounce::withoutBrandScope()->sole()->suppression_id)->toBeNull();
    Log::shouldHaveReceived('warning')->with('messaging.bounces.effect-failed', ['mailbox' => 'operator', 'exception' => RuntimeException::class]);

    $this->app->offsetUnset(AddSuppression::class);
    $this->artisan('messaging:collect-bounces')->assertSuccessful();

    expect($inbox->uidsIn('Processed'))->toBe([$uid])
        ->and(MailBounce::withoutBrandScope()->sole()->suppression_id)->toBe(Suppression::withoutBrandScope()->sole()->getKey());
});

it('reads a server account shared by the operator and a brand once', function (): void {
    $fake = messagingFakeInbox();
    collectBouncesOperator();
    $brand = Brand::factory()->create(['slug' => 'cb-shared']);
    BrandMailSettings::factory()->create(['brand_id' => $brand->getKey(), 'transport' => ['transport' => 'array'], 'bounce' => messagingBrandBounce([
        'imap_host' => 'imap.konventix.example', 'imap_username' => 'bounces', 'imap_password' => 'environment-secret',
    ])]);

    $this->artisan('messaging:collect-bounces')->assertSuccessful();

    expect($fake->opens)->toHaveCount(1);
});

it('tries a second configuration of a shared server account when its password differs', function (): void {
    $fake = messagingFakeInbox();
    collectBouncesOperator();
    $brand = Brand::factory()->create(['slug' => 'cb-other-password']);
    BrandMailSettings::factory()->create(['brand_id' => $brand->getKey(), 'transport' => ['transport' => 'array'], 'bounce' => messagingBrandBounce([
        'imap_host' => 'imap.konventix.example', 'imap_username' => 'bounces', 'imap_password' => 'the-brand-knows-another',
    ])]);

    $this->artisan('messaging:collect-bounces')->assertSuccessful();

    expect($fake->opens)->toHaveCount(2);
});

it('dates a failing mail by its Date header when the server gives no internal date, and files an undated one at once', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-02 12:00:00', 'UTC'));
    $fake = messagingFakeInbox();
    $mailbox = collectBouncesOperator();
    $record = messagingSentDelivery(Brand::factory()->create());
    $inbox = $fake->inbox($mailbox);
    $raw = collectBouncesRaw('rfc3464-postfix-5.1.1.eml', $record);
    $dateLine = 'Date: Mon, 26 Oct 2026 10:15:03 +0100 (CET)';
    $old = $inbox->deliver($raw);
    $undated = $inbox->deliver(str_replace($dateLine, 'Date: not a date', $raw));
    $young = $inbox->deliver(str_replace($dateLine, 'Date: '.now()->subDay()->toRfc2822String(), $raw));
    $this->app->bind(AddSuppression::class, fn () => throw new RuntimeException('suppression list down'));

    $this->artisan('messaging:collect-bounces')->assertSuccessful();

    expect($inbox->uidsIn('Unrecognised'))->toBe([$old, $undated])
        ->and($inbox->uidsIn('INBOX'))->toBe([$young])
        ->and(collectBouncesCounters())->toContain('konventix_mail_bounce_collector_failures_total{mailbox="operator",reason="aged_out"} 2');
});

it('reports a configured mailbox that has never finished a clean pass as stale from its first attempt', function (): void {
    $fake = messagingFakeInbox();
    $mailbox = collectBouncesOperator();
    $fake->failOpen($mailbox, 'auth');

    $this->artisan('messaging:collect-bounces')->assertFailed();

    expect(collectBouncesScrape())->toContain('konventix_mail_bounce_collector_last_success_timestamp_seconds{mailbox="operator"} 0');
});

it('does nothing and says nothing without a configured mailbox', function (): void {
    $fake = messagingFakeInbox();

    $this->artisan('messaging:collect-bounces')->assertSuccessful();

    expect($fake->opens)->toBe([])
        ->and(collectBouncesScrape())->not->toContain('konventix_mail_bounce_collector_last_success_timestamp_seconds{');
});

it('reports when each mailbox last finished a clean pass, and keeps the old value through a failure', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-27 12:00:00', 'UTC'));
    $fake = messagingFakeInbox();
    $mailbox = collectBouncesOperator();

    $this->artisan('messaging:collect-bounces')->assertSuccessful();
    $clean = now()->getTimestamp();

    $this->travel(10)->minutes();
    $fake->failOpen($mailbox, 'connect');
    $this->artisan('messaging:collect-bounces')->assertFailed();

    expect(collectBouncesScrape())->toContain('konventix_mail_bounce_collector_last_success_timestamp_seconds{mailbox="operator"} '.$clean);
});

it('writes one summary log record per mailbox, counts only', function (): void {
    Log::spy();
    $fake = messagingFakeInbox();
    $mailbox = collectBouncesOperator();
    $fake->inbox($mailbox)->deliver(collectBouncesRaw('rfc3464-postfix-5.1.1.eml', messagingSentDelivery(Brand::factory()->create())));

    $this->artisan('messaging:collect-bounces')->assertSuccessful();

    Log::shouldHaveReceived('info')->with('messaging.bounces.collected', Mockery::on(fn (array $context): bool => $context['mailbox'] === 'operator'
        && $context['handled'] === 1
        && $context['hard'] === 1
        && $context['failed'] === null
        && is_int($context['duration_ms'])
        && array_keys($context) === ['mailbox', 'handled', 'hard', 'soft', 'ignored', 'unrecognised', 'unattributed', 'duplicate', 'failed', 'duration_ms']));
});

it('files a mail that throws outside recording under Unrecognised, counts it, logs no address and carries on', function (): void {
    Log::spy();
    $fake = messagingFakeInbox();
    $mailbox = collectBouncesOperator();
    $record = messagingSentDelivery(Brand::factory()->create());
    $inbox = $fake->inbox($mailbox);
    $poison = $inbox->deliver(collectBouncesRaw('rfc3464-postfix-5.1.1.eml', $record));
    $fine = $inbox->deliver(collectBouncesRaw('auto-reply-rfc3834.eml', $record));
    config()->set('app.key', '');

    $this->artisan('messaging:collect-bounces')->assertSuccessful();

    expect($inbox->uidsIn('Unrecognised'))->toBe([$poison])
        ->and($inbox->uidsIn('Processed'))->toBe([$fine])
        ->and(MailBounce::withoutBrandScope()->count())->toBe(0)
        ->and(collectBouncesCounters())->toContain('konventix_mail_bounce_collector_failures_total{mailbox="operator",reason="other"} 1');
    Log::shouldHaveReceived('warning')->with('messaging.bounces.mail-failed', ['mailbox' => 'operator', 'exception' => RuntimeException::class])->once();
});

it('leaves a throwing mail in place when even the move to Unrecognised fails, and carries on', function (): void {
    $fake = messagingFakeInbox();
    $mailbox = collectBouncesOperator();
    $record = messagingSentDelivery(Brand::factory()->create());
    $inbox = $fake->inbox($mailbox);
    $poison = $inbox->deliver(collectBouncesRaw('rfc3464-postfix-5.1.1.eml', $record));
    $inbox->failMovesWith = 'move';
    config()->set('app.key', '');

    $this->artisan('messaging:collect-bounces')->assertSuccessful();

    expect($inbox->uidsIn('INBOX'))->toBe([$poison])
        ->and(collectBouncesCounters())->toContain('konventix_mail_bounce_collector_failures_total{mailbox="operator",reason="other"} 1');
});

it('files a mail whose recording keeps failing once it is older than three days, and keeps younger ones', function (): void {
    Log::spy();
    $this->travelTo(CarbonImmutable::parse('2026-10-27 12:00:00', 'UTC'));
    $fake = messagingFakeInbox();
    $mailbox = collectBouncesOperator();
    $record = messagingSentDelivery(Brand::factory()->create());
    $inbox = $fake->inbox($mailbox);
    $old = $inbox->deliver(collectBouncesRaw('rfc3464-postfix-5.1.1.eml', $record), internalDate: now()->subDays(3)->subMinute()->toImmutable());
    $young = $inbox->deliver(collectBouncesRaw('rfc3464-postfix-5.1.1.eml', $record), internalDate: now()->subDays(3)->addMinute()->toImmutable());
    $this->app->bind(AddSuppression::class, fn () => throw new RuntimeException('suppression list down'));

    $this->artisan('messaging:collect-bounces')->assertSuccessful();

    expect($inbox->uidsIn('Unrecognised'))->toBe([$old])
        ->and($inbox->uidsIn('INBOX'))->toBe([$young])
        ->and(collectBouncesCounters())->toContain('konventix_mail_bounce_collector_failures_total{mailbox="operator",reason="aged_out"} 1');
    Log::shouldHaveReceived('warning')->with('messaging.bounces.aged-out', ['mailbox' => 'operator', 'exception' => RuntimeException::class])->once();
});

it('skips the remaining mailboxes once the run budget is spent, without a fresh heartbeat', function (): void {
    config(['messaging.bounces.run_budget_seconds' => 60]);
    $this->travelTo(CarbonImmutable::parse('2026-10-27 12:00:00', 'UTC'));
    $fake = messagingFakeInbox();
    $operator = collectBouncesOperator();
    $brand = Brand::factory()->create(['slug' => 'cb-late']);
    BrandMailSettings::factory()->create(['brand_id' => $brand->getKey(), 'transport' => ['transport' => 'array'], 'bounce' => messagingBrandBounce()]);
    $fake->inbox($operator)->onRaw = fn () => $this->travel(2)->minutes();
    $fake->inbox($operator)->deliver('From: someone@example.test');

    $this->artisan('messaging:collect-bounces')->assertSuccessful();

    expect($fake->opens)->toHaveCount(1)
        ->and(collectBouncesScrape())->toContain('last_success_timestamp_seconds{mailbox="operator"}')
        ->not->toContain('mailbox="cb-late"');
});

it('is scheduled every five minutes, on one server, with a fifteen-minute mutex', function (): void {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event): bool => str_contains($event->command ?? '', 'messaging:collect-bounces'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('*/5 * * * *')
        ->and($event->onOneServer)->toBeTrue()
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->expiresAt)->toBe(15);
});
