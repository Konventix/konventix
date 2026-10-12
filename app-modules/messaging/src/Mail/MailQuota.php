<?php

declare(strict_types=1);

namespace Konventix\Messaging\Mail;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Enums\MessageStatus;
use Konventix\Messaging\Models\BrandMailSettings;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Platform\Brands\BrandSlugs;
use Konventix\Platform\Observability\Metrics;

/**
 * The sending quota per hour and per day (bugfix round 2026-09-21, Task
 * 14): the deployment's default transport sits behind a mailbox provider
 * that refuses mail past 100 recipients an hour and 500 a day (netcup,
 * `config/messaging.php`), and a burst — a published announcement, a
 * sale's confirmations — used to hit that wall and fail on the transport.
 * `SendMessage` now asks this class before dispatching a non-urgent mail
 * and holds it (`hold_reason = mail_quota`) until the next window opens;
 * `Actions\FlushHeldMessages` releases holds as themselves, asking again
 * so an exhausted window re-holds instead of bursting. A bulk mail is not
 * asked at accept time at all — it is held for the flush, which is the
 * only caller that knows how much it has released but not yet sent (#354).
 *
 * **Scope.** A brand with its own SMTP transport has its own budget, keyed
 * by its brand id; every brand sending through the application's default
 * mailer shares one budget (`default`), because the provider counts the
 * one account they share. The limits are the brand's own row values where
 * set, else the configured defaults.
 *
 * **Counting.** Cache counters per scope and window — `h:<YmdH>` in UTC,
 * `d:<Ymd>` in the scope's timezone — incremented by `Jobs\SendQueuedMessage`
 * where `sent_at` is written, on the mail channel only: a failed send does
 * not count, an urgent one does. Each key is created with `Cache::add()`
 * carrying a TTL past the window's end and then `Cache::increment()`ed,
 * which is atomic on Redis and on the database store alike and never
 * leaves a counter without an expiry. The counters live on the persistent
 * store (`cache.persistent_store`, the noeviction instance, 0.24.0 spec §3):
 * on the evictable cache instance an LRU pass would reset a window's count
 * and let a burst through to the provider's wall.
 *
 * **Windows.** The hourly window is the UTC clock hour. The daily window
 * runs midnight to midnight in the scope's timezone — the same zone the
 * hold is computed in, so the counter and the release never disagree about
 * when a day ends. That zone is the brand's mail-settings timezone only
 * where the brand has a budget of its own; the shared `default` budget's
 * day is a UTC day (Round 4 Task 24, D-MSG-10). A shared budget belongs to
 * one mailbox account, and the provider counts that account's day once —
 * keying it per brand let two brands in different zones spend overlapping
 * days against the same 500, and a hold taken by one of them reopened at a
 * midnight the counter behind it had never reached.
 *
 * **Bulk share.** A bulk send — one row of a fan-out such as an
 * announcement's mail wave (#354) — may use only `bulk_share` of each
 * window (`config/messaging.php`, default 0.7): its limits are the scope's
 * hourly and daily limits times the share, floored, never below one. The
 * reserve above that line is kept for transactional mail — an order
 * confirmation, a password reset — which still sends up to the full limit
 * while a wave waits for the next hour or day to reopen its share (operator
 * decision 2026-09-24: an announcement to all users must never consume the
 * whole quota). Both kinds count against the same counters; the share only
 * moves where a bulk mail stops.
 */
final class MailQuota
{
    public const string HOLD_REASON = 'mail_quota';

    public const string SHARED_SCOPE = 'default';

    public const string WINDOW_HOUR = 'hour';

    public const string WINDOW_DAY = 'day';

    /**
     * How long a `queued` mail row counts as in flight (see `inFlight()`):
     * well past the send job's three attempts and their 10 s / 60 s / 300 s
     * backoff plus a queue backlog, short enough that a row whose job was
     * lost does not keep a budget's bulk share closed for long.
     */
    public const int IN_FLIGHT_MINUTES = 120;

    public function scopeFor(string $brandId): MailQuotaScope
    {
        // Keyed by the message's own brand, never ambient context: the
        // envelope names it, and a flush sweep runs for every brand at once.
        $settings = BrandMailSettings::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->first();

        $transport = $settings?->transport;
        $shared = $settings === null || $transport === null || $transport === [];

        return new MailQuotaScope(
            key: $shared ? self::SHARED_SCOPE : $brandId,
            perHour: max(1, $settings->mail_quota_per_hour ?? (int) config('messaging.mail_quota.per_hour')),
            perDay: max(1, $settings->mail_quota_per_day ?? (int) config('messaging.mail_quota.per_day')),
            // The shared budget's day is a UTC day whatever the brand's own
            // timezone says (Task 24): one account, one day, counted once.
            // A brand with its own transport keeps its own midnight.
            timezone: $shared ? 'UTC' : ($settings->timezone ?? 'UTC'),
            shared: $shared,
            // Clamped: a share of 0 would never let a wave start, and one
            // above 1 would let it past the provider's own limit.
            bulkShare: min(1.0, max(0.1, (float) config('messaging.mail_quota.bulk_share', 0.7))),
        );
    }

    /**
     * Mail already sent in the scope's current hour and day.
     *
     * @return array{hour: int, day: int}
     */
    public function usage(MailQuotaScope $scope, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();

        return [
            self::WINDOW_HOUR => (int) $this->counters()->get($this->hourKey($scope, $now), 0),
            self::WINDOW_DAY => (int) $this->counters()->get($this->dayKey($scope, $now), 0),
        ];
    }

    /**
     * Null while one more mail fits into both windows, else when the next
     * free window opens. `$reserved` is mail this caller has already
     * decided to release but which has not reached the transport yet —
     * the flush sweep counts its own releases so one run cannot let a
     * whole hour's worth through on a counter that still reads zero.
     * `$bulk` applies the scope's bulk share to both limits (see "Bulk
     * share" above).
     */
    public function holdFor(MailQuotaScope $scope, int $reserved = 0, ?CarbonImmutable $now = null, bool $bulk = false): ?MailQuotaHold
    {
        $now ??= CarbonImmutable::now();
        $usage = $this->usage($scope, $now);

        $perHour = $bulk ? $this->bulkLimit($scope->perHour, $scope->bulkShare) : $scope->perHour;
        $perDay = $bulk ? $this->bulkLimit($scope->perDay, $scope->bulkShare) : $scope->perDay;

        $hold = null;

        if ($perHour <= $usage[self::WINDOW_HOUR] + $reserved) {
            $hold = new MailQuotaHold($now->utc()->addHour()->startOfHour(), self::WINDOW_HOUR);
        }

        if ($perDay <= $usage[self::WINDOW_DAY] + $reserved) {
            $tomorrow = $now->setTimezone($scope->timezone)->addDay()->startOfDay()->utc();

            if ($hold === null || $tomorrow->greaterThan($hold->until)) {
                $hold = new MailQuotaHold($tomorrow, self::WINDOW_DAY);
            }
        }

        return $hold;
    }

    /**
     * When the quota will have let `$pending` more bulk mails through (#354,
     * spec §3 decision 8): the start of the window the last of them leaves
     * in — `$now` itself when they all fit into the current hour — or null
     * when nothing is pending, or when the walk finds no end within 31 days.
     *
     * Walks forward hour by hour from the scope's current usage, spending
     * what is left of the hourly window and of the daily one, the day's
     * remainder reset at the budget's midnight (in the scope's timezone,
     * like the counter). The limits are the bulk share's (see "Bulk share"
     * above): a wave is bulk, so the estimate must not promise it the
     * reserve kept for transactional mail.
     *
     * An approximation: it ignores other mail sharing the budget in the
     * windows to come and the queue's own latency, which is why the console
     * says "about".
     */
    public function estimateDrain(MailQuotaScope $scope, int $pending, ?CarbonImmutable $now = null): ?CarbonImmutable
    {
        if ($pending <= 0) {
            return null;
        }

        $now ??= CarbonImmutable::now();
        $usage = $this->usage($scope, $now);

        $perHour = $this->bulkLimit($scope->perHour, $scope->bulkShare);
        $perDay = $this->bulkLimit($scope->perDay, $scope->bulkShare);

        $hourLeft = max(0, $perHour - $usage[self::WINDOW_HOUR]);
        $dayLeft = max(0, $perDay - $usage[self::WINDOW_DAY]);

        $window = $now;
        $day = $now->setTimezone($scope->timezone)->format('Y-m-d');

        for ($step = 0; $step < 24 * 31; $step++) {
            $sent = min($hourLeft, $dayLeft, $pending);
            $pending -= $sent;
            $dayLeft -= $sent;

            if ($pending === 0) {
                return $window;
            }

            $window = $window->utc()->addHour()->startOfHour();
            $hourLeft = $perHour;

            $windowDay = $window->setTimezone($scope->timezone)->format('Y-m-d');

            if ($windowDay !== $day) {
                $day = $windowDay;
                $dayLeft = $perDay;
            }
        }

        return null;
    }

    /**
     * Mail of this scope already handed to the queue but not yet sent: rows
     * `queued` on the mail channel, touched within `IN_FLIGHT_MINUTES` (a
     * release, an attempt's failure and the final `sent`/`failed` all write
     * the row). The counter only moves once the transport accepted a mail,
     * so a sweep that trusted it alone would release another batch every
     * minute while a slow or backing-off worker still holds the last one;
     * the flush adds this to what it reserves (#354).
     *
     * One count per scope. The shared budget spans every brand without a
     * transport of its own, grouped exactly as `scopeFor()` groups them; the
     * transport is an encrypted column, so that set is read and decided here
     * rather than in SQL.
     */
    public function inFlight(MailQuotaScope $scope, ?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();

        $query = MessageRecord::withoutBrandScope()
            ->where('status', MessageStatus::Queued)
            ->where('channel', Channel::Mail)
            ->where('updated_at', '>=', $now->subMinutes(self::IN_FLIGHT_MINUTES));

        if ($scope->shared) {
            $query->whereNotIn('brand_id', $this->brandsWithOwnTransport());
        } else {
            $query->where('brand_id', $scope->key);
        }

        return $query->count();
    }

    /**
     * One mail left the transport for this brand: count it in both windows.
     */
    public function record(string $brandId, ?CarbonImmutable $now = null): void
    {
        $now ??= CarbonImmutable::now();
        $scope = $this->scopeFor($brandId);

        // `add()` seeds the key with a TTL only when it is absent (SET NX on
        // Redis, an insert-or-nothing on the database store), so the
        // increment that follows never creates a counter that lives forever.
        $counters = $this->counters();

        $hourKey = $this->hourKey($scope, $now);
        $counters->add($hourKey, 0, $now->utc()->addHour()->startOfHour()->addHour());
        $counters->increment($hourKey);

        $dayKey = $this->dayKey($scope, $now);
        $counters->add($dayKey, 0, $now->setTimezone($scope->timezone)->addDay()->startOfDay()->addDay());
        $counters->increment($dayKey);
    }

    /**
     * The non-evicting store the window counters live on.
     */
    private function counters(): Repository
    {
        return Cache::store((string) config('cache.persistent_store'));
    }

    /**
     * A mail was held for the quota (ADR-0059): counted per brand slug and
     * the window that closed it. Called where the hold is decided —
     * `SendMessage` at accept time (non-bulk mail), the flush sweep on a
     * re-hold.
     */
    public function recordHold(string $brandId, MailQuotaHold $hold): void
    {
        app(Metrics::class)->increment('mail_quota_held_total', [
            'brand' => BrandSlugs::of($brandId),
            'window' => $hold->window,
        ]);
    }

    /**
     * The brands `scopeFor()` gives a budget of their own.
     *
     * @return list<string>
     */
    private function brandsWithOwnTransport(): array
    {
        return array_values(BrandMailSettings::withoutBrandScope()
            ->whereNotNull('transport')
            ->get(['brand_id', 'transport'])
            ->filter(fn (BrandMailSettings $settings): bool => $settings->transport !== null && $settings->transport !== [])
            ->map(fn (BrandMailSettings $settings): string => $settings->brand_id)
            ->all());
    }

    /**
     * The share of a limit a bulk send may use, floored and never below one
     * so a small budget still lets a wave through a mail at a time. Rounded
     * to six places before flooring, so a product like 100 × 0.29 that binary
     * floating point lands at 28.999… still means 29.
     */
    private function bulkLimit(int $limit, float $share): int
    {
        return max(1, (int) floor(round($limit * $share, 6)));
    }

    private function hourKey(MailQuotaScope $scope, CarbonImmutable $now): string
    {
        return 'messaging:mail-quota:'.$scope->key.':h:'.$now->utc()->format('YmdH');
    }

    private function dayKey(MailQuotaScope $scope, CarbonImmutable $now): string
    {
        return 'messaging:mail-quota:'.$scope->key.':d:'.$now->setTimezone($scope->timezone)->format('Ymd');
    }
}
