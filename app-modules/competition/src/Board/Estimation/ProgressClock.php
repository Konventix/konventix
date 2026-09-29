<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Estimation;

use Carbon\CarbonImmutable;

/**
 * Maps progress time onto wall-clock time through the event's pauses (board
 * design §5.1): inside a stop window the clock advances and progress does
 * not; inside a slow window a minute of progress costs `1 / factor` minutes
 * of clock. Where windows overlap the lowest rate in force wins, so a quiz
 * inside the night stops everything.
 *
 * Pure: pauses in, instants out.
 */
final class ProgressClock
{
    /** @var list<PauseWindow> */
    private readonly array $pauses;

    /**
     * @param  array<PauseWindow>  $pauses
     */
    public function __construct(array $pauses = [])
    {
        usort($pauses, static fn (PauseWindow $a, PauseWindow $b): int => $a->startsAt <=> $b->startsAt);

        $this->pauses = $pauses;
    }

    /**
     * @return list<PauseWindow>
     */
    public function pauses(): array
    {
        return $this->pauses;
    }

    public function rateAt(CarbonImmutable $at): float
    {
        $rate = 1.0;

        foreach ($this->pauses as $pause) {
            if ($pause->covers($at)) {
                $rate = min($rate, $pause->rate());
            }
        }

        return $rate;
    }

    public function activePauseAt(CarbonImmutable $at): ?PauseWindow
    {
        $active = null;

        foreach ($this->pauses as $pause) {
            if ($pause->covers($at) && ($active === null || $pause->rate() < $active->rate())) {
                $active = $pause;
            }
        }

        return $active;
    }

    /** A round that would start inside a stop window starts at its end. */
    public function startAt(CarbonImmutable $at): CarbonImmutable
    {
        $cursor = $at;

        while ($this->rateAt($cursor) === 0.0) {
            $next = $this->nextBoundary($cursor);

            if ($next === null) {
                break;
            }

            $cursor = $next;
        }

        return $cursor;
    }

    public function advance(CarbonImmutable $from, float $progressMinutes): CarbonImmutable
    {
        $cursor = $from;
        $remaining = max(0.0, $progressMinutes) * 60.0;

        while ($remaining > 0.0) {
            $rate = $this->rateAt($cursor);
            $boundary = $this->nextBoundary($cursor);

            if ($boundary === null) {
                return $cursor->addSeconds((int) round($remaining / max($rate, 0.05)));
            }

            $available = ($boundary->getTimestamp() - $cursor->getTimestamp()) * $rate;

            if ($rate > 0.0 && $available >= $remaining) {
                return $cursor->addSeconds((int) round($remaining / $rate));
            }

            $remaining -= $available;
            $cursor = $boundary;
        }

        return $cursor;
    }

    /** Progress minutes the clock grants between two instants; 0 when `$to` is not after `$from`. */
    public function progressBetween(CarbonImmutable $from, CarbonImmutable $to): float
    {
        if ($to <= $from) {
            return 0.0;
        }

        $cursor = $from;
        $seconds = 0.0;

        while ($cursor < $to) {
            $boundary = $this->nextBoundary($cursor);
            $end = $boundary === null || $boundary > $to ? $to : $boundary;

            $seconds += ($end->getTimestamp() - $cursor->getTimestamp()) * $this->rateAt($cursor);
            $cursor = $end;
        }

        return $seconds / 60.0;
    }

    private function nextBoundary(CarbonImmutable $after): ?CarbonImmutable
    {
        $next = null;

        foreach ($this->pauses as $pause) {
            foreach ([$pause->startsAt, $pause->endsAt] as $edge) {
                if ($edge > $after && ($next === null || $edge < $next)) {
                    $next = $edge;
                }
            }
        }

        return $next;
    }
}
