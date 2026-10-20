<?php

declare(strict_types=1);

namespace Konventix\Messaging\Sending;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Messaging\Data\MailWaveSummaryData;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Enums\MessageStatus;
use Konventix\Messaging\Mail\MailQuota;
use Konventix\Messaging\Models\MessageRecord;

/**
 * How far one mail wave has got (#354, spec §3 decision 8): the wave's
 * mail-channel rows — in-app and push are not waves — counted by status,
 * and when it will about be done.
 *
 * This is the cross-module read surface Content's console calls (spec
 * §3.8): Messaging's `Sending`/`Data` are the allow-listed segments, so
 * Content gets a `MailWaveSummaryData` and never a model or a query.
 *
 * `expectedDoneAt` is the later of `MailQuota::estimateDrain()` over the
 * held and queued rows and the latest digest hold (`hold_reason` null)
 * still ahead — a mail waiting for its digest window leaves no earlier,
 * however much quota is free. Null when nothing is pending.
 *
 * Reads without BrandScope (the console runs on the admin host, which
 * hardens it to nothing) and filters by the brand id it is handed.
 */
final class SummariseMailWave
{
    public function __construct(
        private readonly MailQuota $quota,
    ) {}

    public function handle(string $brandId, string $correlationKey, ?CarbonInterface $now = null): MailWaveSummaryData
    {
        $now = CarbonImmutable::instance($now ?? now());

        $counts = $this->rows($brandId, $correlationKey)
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status')
            ->map(fn (mixed $count): int => (int) $count);

        $count = fn (MessageStatus $status): int => $counts->get($status->value, 0);

        $held = $count(MessageStatus::Held);
        $queued = $count(MessageStatus::Queued);

        return new MailWaveSummaryData(
            sent: $count(MessageStatus::Sent) + $count(MessageStatus::Bounced),
            queued: $queued,
            held: $held,
            failed: $count(MessageStatus::Failed),
            suppressed: $count(MessageStatus::Suppressed),
            withheld: $count(MessageStatus::Withheld),
            skipped: $count(MessageStatus::Skipped),
            total: $counts->sum(),
            expectedDoneAt: $this->expectedDoneAt($brandId, $correlationKey, $held + $queued, $now)?->toIso8601String(),
        );
    }

    private function expectedDoneAt(string $brandId, string $correlationKey, int $pending, CarbonImmutable $now): ?CarbonImmutable
    {
        if ($pending === 0) {
            return null;
        }

        $estimate = $this->quota->estimateDrain($this->quota->scopeFor($brandId), $pending, $now);

        $digestUntil = $this->rows($brandId, $correlationKey)
            ->where('status', MessageStatus::Held)
            ->whereNull('hold_reason')
            ->where('hold_until', '>', $now)
            ->max('hold_until');

        $digest = $digestUntil === null ? null : CarbonImmutable::parse($digestUntil, 'UTC');

        if ($estimate === null || $digest === null) {
            return $estimate ?? $digest;
        }

        return $digest->greaterThan($estimate) ? $digest : $estimate;
    }

    /**
     * @return Builder<MessageRecord>
     */
    private function rows(string $brandId, string $correlationKey): Builder
    {
        return MessageRecord::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('correlation_key', $correlationKey)
            ->where('channel', Channel::Mail);
    }
}
