<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\People;

use Carbon\CarbonImmutable;
use Konventix\Competition\Board\Estimation\ProgressClock;
use Konventix\Competition\Enums\PauseKind;

/**
 * Demand and collision rows (board design §5.4): the event window is cut
 * into boxes; each unfinished round's expected participant-minutes
 * (`matches × sides × team size × turnaround`, computed by the caller) are
 * spread evenly over its projected window; a stop zeroes a box, a slow
 * multiplies it by its factor (the rate in force at the box's middle). For
 * collisions, every pair of one person's round windows that overlap adds the
 * overlap minutes to the boxes it falls in; `collision_factor = collision /
 * max(1, demand)`. Finished work contributes nothing. Pure.
 */
final class DemandSlicer
{
    /**
     * @param  list<array{startsAt: CarbonImmutable, endsAt: CarbonImmutable, participantMinutes: float}>  $rounds
     * @param  array<string, list<array{0: CarbonImmutable, 1: CarbonImmutable}>>  $personWindows
     * @return list<array{startsAt: CarbonImmutable, demand: float, collision: float, collisionFactor: float, pause: PauseKind|null}>
     */
    public static function slice(
        CarbonImmutable $from,
        CarbonImmutable $to,
        int $boxMinutes,
        array $rounds,
        array $personWindows,
        ProgressClock $clock,
    ): array {
        $boxSeconds = max(1, $boxMinutes) * 60;
        $boxes = [];

        for ($start = $from; $start < $to; $start = $start->addSeconds($boxSeconds)) {
            $end = $start->addSeconds($boxSeconds);
            $middle = $start->addSeconds(intdiv($boxSeconds, 2));
            $demand = 0.0;

            foreach ($rounds as $round) {
                $span = $round['endsAt']->getTimestamp() - $round['startsAt']->getTimestamp();

                if ($span > 0) {
                    $demand += $round['participantMinutes'] * (self::overlap($start, $end, $round['startsAt'], $round['endsAt']) / $span);
                }
            }

            $demand *= $clock->rateAt($middle);
            $collision = 0.0;

            foreach ($personWindows as $windows) {
                $count = count($windows);

                for ($i = 0; $i < $count; $i++) {
                    for ($j = $i + 1; $j < $count; $j++) {
                        $overlapStart = max($windows[$i][0], $windows[$j][0]);
                        $overlapEnd = min($windows[$i][1], $windows[$j][1]);

                        if ($overlapEnd > $overlapStart) {
                            $collision += self::overlap($start, $end, $overlapStart, $overlapEnd) / 60;
                        }
                    }
                }
            }

            $boxes[] = [
                'startsAt' => $start,
                'demand' => $demand,
                'collision' => $collision,
                'collisionFactor' => $collision / max(1.0, $demand),
                'pause' => $clock->activePauseAt($middle)?->kind,
            ];
        }

        return $boxes;
    }

    /** Seconds of `[a, b)` inside `[c, d)`. */
    private static function overlap(CarbonImmutable $a, CarbonImmutable $b, CarbonImmutable $c, CarbonImmutable $d): float
    {
        return (float) max(0, min($b->getTimestamp(), $d->getTimestamp()) - max($a->getTimestamp(), $c->getTimestamp()));
    }
}
