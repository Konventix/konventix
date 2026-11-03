<?php

declare(strict_types=1);

namespace Konventix\Messaging\Notices;

use Carbon\CarbonImmutable;

/**
 * An operator's on-call plan as plain values (#649 AP6, D-NTF-10/-11), and
 * the two questions asked of it: who is on call at an instant, and where are
 * the gaps.
 *
 * Slots are wall-clock times in `$zone`: a slot belongs to the weekday it
 * starts on, and one whose end is at or before its start runs past midnight
 * into the next day (so `00:00`-`00:00` is the whole day). Wall-clock semantics make daylight saving fall out
 * right without special cases: a slot "22:00-06:00" is eight hours in
 * summer and nine on the night the clocks go back, because the people on
 * call are those whose slot the local clock says is running.
 *
 * An override replaces the pattern inside its range, whatever the pattern
 * says; an override without a person is an explicit gap. Overlapping
 * overrides add up (two people for the same holiday).
 */
final readonly class OnCallPlan
{
    private const int DAY = 86400;

    /**
     * @param  list<array{weekday: int, start: int, end: int, userId: string}>  $slots  start and end in seconds since local midnight
     * @param  list<array{startsAt: CarbonImmutable, endsAt: CarbonImmutable, userId: string|null}>  $overrides
     */
    public function __construct(
        public string $zone,
        private array $slots,
        private array $overrides,
    ) {}

    /**
     * Seconds since midnight of an `H:i` or `H:i:s` time.
     */
    public static function seconds(string $time): int
    {
        $parts = array_map('intval', explode(':', $time));

        return ($parts[0] * 3600) + (($parts[1] ?? 0) * 60) + ($parts[2] ?? 0);
    }

    /**
     * Whether an override, rather than the pattern, answers at this instant.
     */
    public function overriddenAt(CarbonImmutable $at): bool
    {
        return $this->overridesAt($at) !== [];
    }

    /**
     * @return list<array{startsAt: CarbonImmutable, endsAt: CarbonImmutable, userId: string|null}>
     */
    private function overridesAt(CarbonImmutable $at): array
    {
        return array_values(array_filter(
            $this->overrides,
            static fn (array $override): bool => $override['startsAt']->lte($at) && $at->lt($override['endsAt']),
        ));
    }

    /**
     * @return list<string> account ids, empty for a gap
     */
    public function usersAt(CarbonImmutable $at): array
    {
        $covering = $this->overridesAt($at);

        if ($covering !== []) {
            return array_values(array_unique(array_filter(
                array_column($covering, 'userId'),
                static fn (?string $userId): bool => $userId !== null,
            )));
        }

        $local = $at->setTimezone($this->zone);
        $weekday = $local->isoWeekday();
        $yesterday = $weekday === 1 ? 7 : $weekday - 1;
        $second = ($local->hour * 3600) + ($local->minute * 60) + $local->second;
        $users = [];

        foreach ($this->slots as $slot) {
            $crossesMidnight = $slot['end'] <= $slot['start'];

            $running = ($slot['weekday'] === $weekday && $second >= $slot['start'] && ($crossesMidnight || $second < $slot['end']))
                || ($crossesMidnight && $slot['weekday'] === $yesterday && $second < $slot['end']);

            if ($running) {
                $users[] = $slot['userId'];
            }
        }

        return array_values(array_unique($users));
    }

    /**
     * The stretches inside [from, until) where nobody is on call, as
     * `[start, end]` pairs of UTC instants, adjacent stretches merged.
     *
     * The answer only changes at a slot boundary or an override edge, so
     * those are collected for every local day in range and the plan is read
     * once per stretch between them.
     *
     * @return list<array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    public function gaps(CarbonImmutable $from, CarbonImmutable $until): array
    {
        $points = [$from->getTimestamp() => $from, $until->getTimestamp() => $until];
        $day = $from->setTimezone($this->zone)->startOfDay()->subDay();
        $last = $until->setTimezone($this->zone)->startOfDay()->addDay();

        for (; $day->lte($last); $day = $day->addDay()) {
            foreach ($this->slots as $slot) {
                foreach ([$slot['start'], $slot['end']] as $second) {
                    $point = $day->setTime(intdiv($second % self::DAY, 3600), intdiv($second % 3600, 60), $second % 60)->utc();
                    $points[$point->getTimestamp()] = $point;
                }
            }
        }

        foreach ($this->overrides as $override) {
            foreach ([$override['startsAt'], $override['endsAt']] as $point) {
                $points[$point->getTimestamp()] = $point;
            }
        }

        ksort($points);
        $points = array_values(array_filter(
            $points,
            static fn (CarbonImmutable $point): bool => $point->gte($from) && $point->lte($until),
        ));

        /** @var list<array{0: CarbonImmutable, 1: CarbonImmutable}> $gaps */
        $gaps = [];

        foreach ($points as $index => $start) {
            $end = $points[$index + 1] ?? null;

            if ($end === null || $this->usersAt($start) !== []) {
                continue;
            }

            $previous = count($gaps) - 1;

            if ($previous >= 0 && $gaps[$previous][1]->equalTo($start)) {
                $gaps[$previous] = [$gaps[$previous][0], $end];
            } else {
                $gaps[] = [$start, $end];
            }
        }

        return $gaps;
    }
}
