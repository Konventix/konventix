<?php

declare(strict_types=1);

namespace Konventix\Compliance\Retention;

use Konventix\Compliance\Enums\RetentionClockStart;
use Konventix\Compliance\Events\RetentionPeriodElapsed;
use Konventix\Compliance\Models\RetentionClock;
use Konventix\Compliance\Models\RetentionRule;

/**
 * The signals a retention rule would emit right now: one place for the cutoff
 * arithmetic, so the daily sweep and the dry-run report (#699) cannot drift
 * apart. Emits nothing and touches no foreign table.
 *
 * A record-age rule yields one signal with the cutoff `now - months`; an
 * event-scoped rule yields one signal per concluded event whose period has run
 * out, carrying the event id and the moment the period ended.
 */
final class PendingRetentionSignals
{
    /**
     * @return list<RetentionPeriodElapsed>
     */
    public function forRule(RetentionRule $rule): array
    {
        return $this->for(
            ruleId: (string) $rule->getKey(),
            brandId: $rule->brand_id,
            category: $rule->data_category,
            months: $rule->retention_months,
            clockStart: $rule->clock_start,
        );
    }

    /**
     * @return list<RetentionPeriodElapsed>
     */
    public function for(string $ruleId, ?string $brandId, string $category, int $months, RetentionClockStart $clockStart): array
    {
        if ($clockStart === RetentionClockStart::RecordAge) {
            return [new RetentionPeriodElapsed(
                ruleId: $ruleId,
                brandId: $brandId,
                dataCategory: $category,
                cutoffAt: now()->subMonths($months)->toIso8601String(),
            )];
        }

        $signals = [];

        $clocks = RetentionClock::query()
            ->when($brandId !== null, fn ($query) => $query->where('brand_id', $brandId))
            ->where('concluded_at', '<=', now()->subMonths($months))
            ->get();

        foreach ($clocks as $clock) {
            $signals[] = new RetentionPeriodElapsed(
                ruleId: $ruleId,
                brandId: $clock->brand_id,
                dataCategory: $category,
                cutoffAt: $clock->concluded_at->copy()->addMonths($months)->toIso8601String(),
                eventId: $clock->event_id,
            );
        }

        return $signals;
    }
}
