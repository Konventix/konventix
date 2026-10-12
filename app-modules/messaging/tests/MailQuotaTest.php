<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Konventix\Content\Actions\PublishEntry;
use Konventix\Content\Enums\Urgency;
use Konventix\Content\Models\ContentEntry;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Enums\MessageStatus;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Messaging\Mail\MailQuota;
use Konventix\Messaging\Models\BrandMailSettings;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Platform\Models\Brand;

/**
 * The sending quota's arithmetic (bugfix round 2026-09-21, Task 14): which
 * budget a brand counts against, when a window reopens — in the budget's
 * own timezone for the day, which is the brand's only where the brand has
 * its own transport and UTC for the shared one (Round 4 Task 24) — and
 * that the counters expire with their window. Helper names prefixed —
 * Pest helpers are process-global.
 */
function mailQuotaSettingsFor(Brand $brand, array $attributes = []): BrandMailSettings
{
    return BrandMailSettings::factory()->create(['brand_id' => $brand->getKey(), ...$attributes]);
}

/**
 * Three members of `$brand` and one announcement to them (#354); returns
 * the wave's mail rows reader.
 *
 * @return Closure(): Collection<int, MessageRecord>
 */
function mailQuotaWave(Brand $brand, Urgency $urgency): Closure
{
    foreach (['one', 'two', 'three'] as $name) {
        announcementWaveMember($brand->getKey(), "{$name}@example.test", 'de');
    }

    app(PublishEntry::class)->handle(ContentEntry::factory()->announcement($urgency)->create());

    return fn (): Collection => MessageRecord::withoutBrandScope()->where('channel', Channel::Mail)->get();
}

it('shares the default budget between brands without a transport and gives a brand with one its own', function (): void {
    config(['messaging.mail_quota.per_hour' => 100, 'messaging.mail_quota.per_day' => 500]);

    $bare = Brand::factory()->create(['slug' => 'mq-bare']);
    $configured = Brand::factory()->create(['slug' => 'mq-own']);
    mailQuotaSettingsFor($configured, ['transport' => ['transport' => 'array'], 'mail_quota_per_hour' => 20]);

    $quota = app(MailQuota::class);

    $shared = $quota->scopeFor($bare->getKey());
    expect($shared->key)->toBe(MailQuota::SHARED_SCOPE)
        ->and($shared->shared)->toBeTrue()
        ->and($shared->perHour)->toBe(100)
        ->and($shared->perDay)->toBe(500)
        ->and($shared->timezone)->toBe('UTC');

    $own = $quota->scopeFor($configured->getKey());
    expect($own->key)->toBe($configured->getKey())
        ->and($own->shared)->toBeFalse()
        ->and($own->perHour)->toBe(20)
        // Only the hourly override was set; the day keeps the default.
        ->and($own->perDay)->toBe(500);
});

it('counts a sent mail into the current hour and day and forgets it when the hour rolls over', function (): void {
    $brand = Brand::factory()->create(['slug' => 'mq-count']);
    $quota = app(MailQuota::class);
    $scope = $quota->scopeFor($brand->getKey());

    $this->travelTo(Carbon::parse('2026-09-21 14:20:00', 'UTC'));
    $quota->record($brand->getKey());
    $quota->record($brand->getKey());

    expect($quota->usage($scope))->toBe(['hour' => 2, 'day' => 2]);

    $this->travelTo(Carbon::parse('2026-09-21 15:00:00', 'UTC'));
    expect($quota->usage($scope))->toBe(['hour' => 0, 'day' => 2]);

    $this->travelTo(Carbon::parse('2026-09-22 00:00:00', 'UTC'));
    expect($quota->usage($scope))->toBe(['hour' => 0, 'day' => 0]);
});

it('holds until the next clock hour once the hourly budget is spent', function (): void {
    config(['messaging.mail_quota.per_hour' => 2, 'messaging.mail_quota.per_day' => 500]);
    $brand = Brand::factory()->create(['slug' => 'mq-hour']);
    $quota = app(MailQuota::class);
    $scope = $quota->scopeFor($brand->getKey());

    $this->travelTo(Carbon::parse('2026-09-21 14:20:00', 'UTC'));
    $quota->record($brand->getKey());

    expect($quota->holdFor($scope))->toBeNull();

    $quota->record($brand->getKey());

    $hold = $quota->holdFor($scope);
    expect($hold?->window)->toBe('hour')
        ->and($hold?->until->toDateTimeString())->toBe('2026-09-21 15:00:00');

    // Mail this caller has already decided to release counts as spent.
    $this->travelTo(Carbon::parse('2026-09-21 15:00:00', 'UTC'));
    expect($quota->holdFor($scope))->toBeNull()
        ->and($quota->holdFor($scope, reserved: 2)?->window)->toBe('hour');
});

it('closes the daily window at midnight in the brand timezone, and the later window wins', function (): void {
    config(['messaging.mail_quota.per_hour' => 1, 'messaging.mail_quota.per_day' => 1]);
    $brand = Brand::factory()->create(['slug' => 'mq-day']);
    // Its own transport, so its own budget — and with it its own midnight
    // (Task 24: only the shared budget is forced onto the UTC day).
    mailQuotaSettingsFor($brand, ['transport' => ['transport' => 'array'], 'timezone' => 'Europe/Berlin']);
    $quota = app(MailQuota::class);
    $scope = $quota->scopeFor($brand->getKey());

    expect($scope->key)->toBe($brand->getKey())
        ->and($scope->timezone)->toBe('Europe/Berlin');

    // 22:30 in Berlin (CEST): the Berlin day ends at 22:00 UTC, not at 00:00.
    $this->travelTo(Carbon::parse('2026-09-21 20:30:00', 'UTC'));
    $quota->record($brand->getKey());

    $hold = $quota->holdFor($scope);
    expect($hold?->window)->toBe('day')
        ->and($hold?->until->toDateTimeString())->toBe('2026-09-21 22:00:00');

    // Past Berlin midnight the day count is fresh even though the UTC date
    // has not changed — the counter and the hold agree on the same clock.
    $this->travelTo(Carbon::parse('2026-09-21 22:00:00', 'UTC'));
    expect($quota->usage($scope)['day'])->toBe(0)
        ->and($quota->holdFor($scope))->toBeNull();
});

it('rolls the shared budget day at UTC midnight even for a brand in another timezone', function (): void {
    // Task 24 (D-MSG-10): one mailbox account, one day. A brand on the
    // application's default mailer shares the `default` budget, so its own
    // mail-settings timezone must not move that budget's midnight — two
    // brands in different zones would otherwise spend overlapping days
    // against the same daily allowance.
    config(['messaging.mail_quota.per_hour' => 500, 'messaging.mail_quota.per_day' => 1]);
    $brand = Brand::factory()->create(['slug' => 'mq-shared-tz']);
    mailQuotaSettingsFor($brand, ['timezone' => 'Europe/Berlin']);
    $quota = app(MailQuota::class);
    $scope = $quota->scopeFor($brand->getKey());

    expect($scope->key)->toBe(MailQuota::SHARED_SCOPE)
        ->and($scope->shared)->toBeTrue()
        ->and($scope->timezone)->toBe('UTC');

    // 22:30 in Berlin, 20:30 UTC: the budget's day ends at 00:00 UTC.
    $this->travelTo(Carbon::parse('2026-09-21 20:30:00', 'UTC'));
    $quota->record($brand->getKey());

    $hold = $quota->holdFor($scope);
    expect($hold?->window)->toBe('day')
        ->and($hold?->until->toDateTimeString())->toBe('2026-09-22 00:00:00')
        ->and(Cache::store(config('cache.persistent_store'))->get('messaging:mail-quota:default:d:20260921'))->toBe(1);

    // Berlin's midnight leaves the shared count where it was...
    $this->travelTo(Carbon::parse('2026-09-21 22:00:00', 'UTC'));
    expect($quota->usage($scope)['day'])->toBe(1)
        ->and($quota->holdFor($scope)?->window)->toBe('day');

    // ...and UTC midnight is what reopens it.
    $this->travelTo(Carbon::parse('2026-09-22 00:00:00', 'UTC'));
    expect($quota->usage($scope)['day'])->toBe(0)
        ->and($quota->holdFor($scope))->toBeNull();
});

it('seeds every counter with an expiry so a window can never live forever', function (): void {
    $brand = Brand::factory()->create(['slug' => 'mq-ttl']);
    $quota = app(MailQuota::class);

    $this->travelTo(Carbon::parse('2026-09-21 14:20:00', 'UTC'));
    $quota->record($brand->getKey());

    expect(Cache::store(config('cache.persistent_store'))->get('messaging:mail-quota:default:h:2026092114'))->toBe(1)
        ->and(Cache::store(config('cache.persistent_store'))->get('messaging:mail-quota:default:d:20260921'))->toBe(1);

    // The array store honours expiries: two hours on, the hour key is gone
    // by itself and the day key still stands; two days on, both are gone.
    $this->travelTo(Carbon::parse('2026-09-21 16:20:00', 'UTC'));
    expect(Cache::store(config('cache.persistent_store'))->get('messaging:mail-quota:default:h:2026092114'))->toBeNull()
        ->and(Cache::store(config('cache.persistent_store'))->get('messaging:mail-quota:default:d:20260921'))->toBe(1);

    $this->travelTo(Carbon::parse('2026-09-23 00:20:00', 'UTC'));
    expect(Cache::store(config('cache.persistent_store'))->get('messaging:mail-quota:default:d:20260921'))->toBeNull();
});

it('keeps a share of every window for mail that is not bulk', function (): void {
    // Operator decision 2026-09-24 (#354, spec §3.5a): a bulk fan-out may
    // use only `bulk_share` of each window. 10 × 0.7 = 7 bulk mails an
    // hour; the remaining 3 stay for transactional mail up to the full 10.
    config([
        'messaging.mail_quota.per_hour' => 10,
        'messaging.mail_quota.per_day' => 500,
        'messaging.mail_quota.bulk_share' => 0.7,
    ]);
    $brand = Brand::factory()->create(['slug' => 'mq-bulk-hour']);
    $quota = app(MailQuota::class);
    $scope = $quota->scopeFor($brand->getKey());

    expect($scope->bulkShare)->toBe(0.7);

    $this->travelTo(Carbon::parse('2026-09-21 14:20:00', 'UTC'));

    // Six sent: the seventh bulk mail still fits.
    foreach (range(1, 6) as $ignored) {
        $quota->record($brand->getKey());
    }
    expect($quota->holdFor($scope, bulk: true))->toBeNull();

    // Seven sent: the eighth bulk mail waits for the next UTC hour...
    $quota->record($brand->getKey());
    $hold = $quota->holdFor($scope, bulk: true);
    expect($hold?->window)->toBe('hour')
        ->and($hold?->until->toDateTimeString())->toBe('2026-09-21 15:00:00')
        // ...while mail that is not bulk still goes out.
        ->and($quota->holdFor($scope))->toBeNull();

    // Nine sent: the tenth non-bulk mail fits; ten sent: it is held too.
    $quota->record($brand->getKey());
    $quota->record($brand->getKey());
    expect($quota->holdFor($scope))->toBeNull();

    $quota->record($brand->getKey());
    expect($quota->holdFor($scope)?->window)->toBe('hour');

    // The next hour reopens the bulk share.
    $this->travelTo(Carbon::parse('2026-09-21 15:00:00', 'UTC'));
    expect($quota->holdFor($scope, bulk: true))->toBeNull();
});

it('keeps a share of the daily window for mail that is not bulk', function (): void {
    // Same arithmetic on the day: 10 × 0.7 = 7 bulk mails a day. The shared
    // budget's day is a UTC day, so the hold reopens at 00:00 UTC.
    config([
        'messaging.mail_quota.per_hour' => 500,
        'messaging.mail_quota.per_day' => 10,
        'messaging.mail_quota.bulk_share' => 0.7,
    ]);
    $brand = Brand::factory()->create(['slug' => 'mq-bulk-day']);
    $quota = app(MailQuota::class);
    $scope = $quota->scopeFor($brand->getKey());

    $this->travelTo(Carbon::parse('2026-09-21 14:20:00', 'UTC'));

    foreach (range(1, 7) as $ignored) {
        $quota->record($brand->getKey());
    }

    $hold = $quota->holdFor($scope, bulk: true);
    expect($hold?->window)->toBe('day')
        ->and($hold?->until->toDateTimeString())->toBe('2026-09-22 00:00:00')
        ->and($quota->holdFor($scope))->toBeNull();

    foreach (range(1, 3) as $ignored) {
        $quota->record($brand->getKey());
    }
    expect($quota->holdFor($scope)?->window)->toBe('day');
});

it('never lets the bulk limit fall below one', function (): void {
    // 1 × 0.1 = 0.1, floored to 0 — raised to 1, or a wave could never
    // send on a small budget at all.
    config([
        'messaging.mail_quota.per_hour' => 1,
        'messaging.mail_quota.per_day' => 500,
        'messaging.mail_quota.bulk_share' => 0.1,
    ]);
    $brand = Brand::factory()->create(['slug' => 'mq-bulk-min']);
    $quota = app(MailQuota::class);
    $scope = $quota->scopeFor($brand->getKey());

    $this->travelTo(Carbon::parse('2026-09-21 14:20:00', 'UTC'));
    expect($quota->holdFor($scope, bulk: true))->toBeNull();

    $quota->record($brand->getKey());
    expect($quota->holdFor($scope, bulk: true)?->window)->toBe('hour');

    // A share outside 0.1..1.0 in the environment is clamped when read.
    config(['messaging.mail_quota.bulk_share' => 0.0]);
    expect($quota->scopeFor($brand->getKey())->bulkShare)->toBe(0.1);

    config(['messaging.mail_quota.bulk_share' => 2.5]);
    expect($quota->scopeFor($brand->getKey())->bulkShare)->toBe(1.0);
});

it('waves a normal announcement through the hourly budget after the digest window', function (): void {
    // 3 an hour × bulk share 0.7 = 2.1, floored: two wave mails an hour.
    config([
        'messaging.mail_quota.per_hour' => 3,
        'messaging.mail_quota.per_day' => 500,
        'messaging.mail_quota.bulk_share' => 0.7,
    ]);
    $brand = $this->withBrand();
    $this->travelTo(Carbon::parse('2026-09-22 17:00:00', 'UTC'));

    $mailRows = mailQuotaWave($brand, Urgency::Normal);

    // A normal announcement waits for its digest window (17:00 + 30 min)
    // first; the quota is not asked yet.
    expect($mailRows()->pluck('status')->unique()->all())->toBe([MessageStatus::Held])
        ->and($mailRows())->toHaveCount(3);

    // 17:31: the window is due. Two fit the hour's bulk share, the third is
    // re-held for the quota until the next UTC hour, 18:00.
    $this->travelTo(Carbon::parse('2026-09-22 17:31:00', 'UTC'));
    $this->artisan('messaging:flush-held')->assertSuccessful();

    $rows = $mailRows();
    $held = $rows->where('status', MessageStatus::Held);
    expect($rows->where('status', MessageStatus::Sent))->toHaveCount(2)
        ->and($held)->toHaveCount(1)
        ->and($held->sole()->hold_reason)->toBe(MailQuota::HOLD_REASON)
        ->and($held->sole()->hold_until?->toDateTimeString())->toBe('2026-09-22 18:00:00');

    // 18:00:30: a fresh hour, the last one leaves.
    $this->travelTo(Carbon::parse('2026-09-22 18:00:30', 'UTC'));
    $this->artisan('messaging:flush-held')->assertSuccessful();

    expect($mailRows()->pluck('status')->unique()->all())->toBe([MessageStatus::Sent]);
});

it('sends an urgent announcement on the next flush, paced by the bulk share', function (): void {
    // Same budget: two wave mails an hour. Urgent skips the digest window,
    // but a wave is `bulk`: every mail is written held for the flush, which
    // is where the quota is counted, and the third waits for the next hour.
    config([
        'messaging.mail_quota.per_hour' => 3,
        'messaging.mail_quota.per_day' => 500,
        'messaging.mail_quota.bulk_share' => 0.7,
    ]);
    $brand = $this->withBrand();
    $this->travelTo(Carbon::parse('2026-09-22 17:00:00', 'UTC'));

    $mailRows = mailQuotaWave($brand, Urgency::Urgent);

    expect($mailRows()->pluck('status')->unique()->all())->toBe([MessageStatus::Held])
        ->and($mailRows()->pluck('hold_reason')->unique()->all())->toBe([MailQuota::HOLD_REASON]);

    // The next every-minute run, still inside 17:00.
    $this->travelTo(Carbon::parse('2026-09-22 17:00:40', 'UTC'));
    $this->artisan('messaging:flush-held')->assertSuccessful();

    $rows = $mailRows();
    $held = $rows->where('status', MessageStatus::Held);
    expect($rows->where('status', MessageStatus::Sent))->toHaveCount(2)
        ->and($held)->toHaveCount(1)
        ->and($held->sole()->hold_reason)->toBe(MailQuota::HOLD_REASON)
        ->and($held->sole()->hold_until?->toDateTimeString())->toBe('2026-09-22 18:00:00');
});

it('paces an urgent wave whose mails only count once a worker has sent them', function (): void {
    // Production: the send job runs later on a worker, and the quota
    // counter only moves when the transport accepted a mail. Faking the
    // send job reproduces that — the counter reads zero for the whole wave,
    // so an accept-time check would let all five through.
    // 3 an hour × bulk share 0.7 = 2.1, floored: two wave mails an hour.
    config([
        'messaging.mail_quota.per_hour' => 3,
        'messaging.mail_quota.per_day' => 500,
        'messaging.mail_quota.bulk_share' => 0.7,
    ]);
    $brand = $this->withBrand();
    $this->travelTo(Carbon::parse('2026-09-22 17:00:00', 'UTC'));
    Queue::fake([SendQueuedMessage::class]);

    foreach (range(1, 5) as $n) {
        announcementWaveMember($brand->getKey(), "member{$n}@example.test", 'de');
    }

    app(PublishEntry::class)->handle(ContentEntry::factory()->announcement(Urgency::Urgent)->mailFullText()->create());

    $mailRows = fn (): Collection => MessageRecord::withoutBrandScope()->where('channel', Channel::Mail)->get();

    $rows = $mailRows();
    expect($rows)->toHaveCount(5)
        ->and($rows->pluck('status')->unique()->all())->toBe([MessageStatus::Held])
        ->and($rows->pluck('hold_reason')->unique()->all())->toBe([MailQuota::HOLD_REASON])
        ->and($rows->every(fn (MessageRecord $row): bool => $row->hold_until !== null && $row->hold_until->lessThanOrEqualTo(now())))->toBeTrue();

    $this->artisan('messaging:flush-held')->assertSuccessful();

    // The flush counts its own two releases: the other three wait for 18:00.
    $rows = $mailRows();
    $held = $rows->where('status', MessageStatus::Held);
    expect($rows->where('status', MessageStatus::Queued))->toHaveCount(2)
        ->and($held)->toHaveCount(3)
        ->and($held->map(fn (MessageRecord $row): ?string => $row->hold_until?->toDateTimeString())->unique()->values()->all())->toBe(['2026-09-22 18:00:00'])
        ->and(Queue::pushed(SendQueuedMessage::class, fn (SendQueuedMessage $job): bool => $job->message->channel === Channel::Mail->value))->toHaveCount(2);
});

it('does not release more bulk mail while the last batch is still in flight', function (): void {
    // 3 an hour × bulk share 0.7 = 2.1, floored: two wave mails an hour.
    config([
        'messaging.mail_quota.per_hour' => 3,
        'messaging.mail_quota.per_day' => 500,
        'messaging.mail_quota.bulk_share' => 0.7,
    ]);
    $brand = $this->withBrand();
    $this->travelTo(Carbon::parse('2026-09-22 17:00:00', 'UTC'));
    // No worker runs: released mail stays `queued`, as behind a slow or
    // backing-off transport, and the counter does not move.
    Queue::fake([SendQueuedMessage::class]);

    foreach (range(1, 5) as $n) {
        announcementWaveMember($brand->getKey(), "member{$n}@example.test", 'de');
    }

    app(PublishEntry::class)->handle(ContentEntry::factory()->announcement(Urgency::Urgent)->mailFullText()->create());

    $mailRows = fn (): Collection => MessageRecord::withoutBrandScope()->where('channel', Channel::Mail)->get();
    $releasedMail = fn (): int => Queue::pushed(SendQueuedMessage::class, fn (SendQueuedMessage $job): bool => $job->message->channel === Channel::Mail->value)->count();

    // 17:00:30: counter 0, nothing in flight → 2 released (the bulk limit),
    // 3 re-held until 18:00.
    $this->travelTo(Carbon::parse('2026-09-22 17:00:30', 'UTC'));
    $this->artisan('messaging:flush-held')->assertSuccessful();
    expect($releasedMail())->toBe(2)
        ->and($mailRows()->where('status', MessageStatus::Queued))->toHaveCount(2);

    // 18:00:30: a fresh hour, so the counter reads 0 — but the 2 are still
    // queued and will count in this hour once sent: 0 + 2 in flight = 2 =
    // limit → nothing more released, the 3 move to 19:00.
    $this->travelTo(Carbon::parse('2026-09-22 18:00:30', 'UTC'));
    $this->artisan('messaging:flush-held')->assertSuccessful();
    expect($releasedMail())->toBe(2)
        ->and($mailRows()->where('status', MessageStatus::Held)->map(fn (MessageRecord $row): ?string => $row->hold_until?->toDateTimeString())->unique()->values()->all())
        ->toBe(['2026-09-22 19:00:00']);

    // 18:01: the worker sends the 2, exactly as the job does: counted, then
    // marked sent. Counter 2 + 0 in flight = 2 = limit → still nothing. Held
    // rows made due now so the sweep has to decide.
    $this->travelTo(Carbon::parse('2026-09-22 18:01:00', 'UTC'));
    $mailRows()->where('status', MessageStatus::Queued)->each(function (MessageRecord $row) use ($brand): void {
        app(MailQuota::class)->record($brand->getKey());
        $row->forceFill(['status' => MessageStatus::Sent, 'sent_at' => now()])->save();
    });
    MessageRecord::withoutBrandScope()->where('status', MessageStatus::Held)->update(['hold_until' => now()]);
    $this->artisan('messaging:flush-held')->assertSuccessful();
    expect($releasedMail())->toBe(2)
        ->and($mailRows()->where('status', MessageStatus::Held))->toHaveCount(3);

    // 19:00:30: counter 0, nothing in flight → 2 more released, 1 left.
    $this->travelTo(Carbon::parse('2026-09-22 19:00:30', 'UTC'));
    $this->artisan('messaging:flush-held')->assertSuccessful();
    expect($releasedMail())->toBe(4)
        ->and($mailRows()->where('status', MessageStatus::Held))->toHaveCount(1);
});

it('counts on the persistent store, out of reach of the evictable cache', function (): void {
    // A store of its own, so a count landing on the default store instead
    // cannot pass for one on the persistent store (both are `array` in the suite).
    config([
        'cache.stores.mail-quota-persistent-probe' => ['driver' => 'array'],
        'cache.persistent_store' => 'mail-quota-persistent-probe',
    ]);

    $brand = Brand::factory()->create(['slug' => 'mq-persistent']);
    $quota = app(MailQuota::class);

    $this->travelTo(Carbon::parse('2026-09-21 14:20:00', 'UTC'));
    $quota->record($brand->getKey());

    expect(Cache::store('mail-quota-persistent-probe')->get('messaging:mail-quota:default:h:2026092114'))->toBe(1)
        ->and(Cache::get('messaging:mail-quota:default:h:2026092114'))->toBeNull();

    // The default store flushed (an eviction, a `cache:clear`) leaves the count standing.
    Cache::flush();
    expect($quota->usage($quota->scopeFor($brand->getKey()))['hour'])->toBe(1);
});
