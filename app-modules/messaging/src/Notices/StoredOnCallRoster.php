<?php

declare(strict_types=1);

namespace Konventix\Messaging\Notices;

use Carbon\CarbonImmutable;
use Konventix\Messaging\Contracts\OnCallRoster;
use Konventix\Messaging\Models\OnCallOverride;
use Konventix\Messaging\Models\OnCallSlot;

/**
 * The on-call roster an operator maintains (#649 AP6, D-NTF-10/-11): the
 * weekly pattern plus overrides, read from Messaging's tables and resolved
 * when a stage fires. An override beats the pattern; several people may be on
 * call; an empty list is a gap and the engine carries on with the next stage
 * at once.
 */
final class StoredOnCallRoster implements OnCallRoster
{
    public function __construct(private readonly OnCallZone $zone) {}

    public function usersOnCall(string $operatorId, CarbonImmutable $at): array
    {
        return $this->planFor($operatorId, $at)->usersAt($at);
    }

    /**
     * The operator's plan; overrides that ended before `$since` are left out.
     */
    public function planFor(string $operatorId, ?CarbonImmutable $since = null): OnCallPlan
    {
        $slots = array_values(OnCallSlot::query()->where('operator_id', $operatorId)->get()
            ->map(static fn (OnCallSlot $slot): array => [
                'weekday' => $slot->weekday,
                'start' => OnCallPlan::seconds($slot->starts_at_time),
                'end' => OnCallPlan::seconds($slot->ends_at_time),
                'userId' => $slot->user_id,
            ])
            ->all());

        $overrides = array_values(OnCallOverride::query()
            ->where('operator_id', $operatorId)
            ->when($since !== null, static fn ($query) => $query->where('ends_at', '>', $since))
            ->get()
            ->map(static fn (OnCallOverride $override): array => [
                'startsAt' => $override->starts_at,
                'endsAt' => $override->ends_at,
                'userId' => $override->user_id,
            ])
            ->all());

        return new OnCallPlan($this->zone->for($operatorId), $slots, $overrides);
    }
}
