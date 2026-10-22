<?php

declare(strict_types=1);

namespace Konventix\Competition\Enums;

use Carbon\CarbonInterface;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Entrant;

/**
 * Where a competition's signup stands, as the page-builder blocks word it
 * (D-CMP-46): the lifecycle {@see CompetitionStatus} says whether signup
 * *may* be open, the window says whether it *is*, and the participant limit
 * says whether there is room — three facts a visitor reads as one.
 *
 * Derived from the clock as well as the stored status, because
 * `competition:signup-tick` moves a competition into `SignupClosed` up to a
 * minute after `signup_closes_at`, and a block that waited for it would keep
 * a "Sign up" button on a closed competition (and a cached one even longer).
 * There is no waiting list (D-CMP-38): a full competition is refused, and
 * says so.
 */
enum SignupState: string
{
    /** `Published`, and the window has not opened yet. */
    case Upcoming = 'upcoming';

    /** `Published`, inside the window, with room left (or no limit). */
    case Open = 'open';

    /** `Published`, inside the window, every slot taken. */
    case Full = 'full';

    /** The organizer closed signup, or `signup_closes_at` passed. */
    case Closed = 'closed';

    case Running = 'running';
    case Finished = 'finished';
    case Cancelled = 'cancelled';

    /**
     * The state of a competition a public surface may show (not a draft: a
     * draft is nobody's business and is filtered before this is asked).
     *
     * `$held` is the number of entrants holding a slot
     * ({@see Entrant::countSlotHolders()}),
     * the number `EnterCompetition` measures the limit against.
     */
    public static function of(Competition $competition, int $held, ?CarbonInterface $now = null): self
    {
        $now ??= now();

        return match ($competition->status) {
            CompetitionStatus::Cancelled => self::Cancelled,
            CompetitionStatus::Finished => self::Finished,
            CompetitionStatus::Running => self::Running,
            CompetitionStatus::SignupClosed => self::Closed,
            // Never reached by a public surface; "not open yet" is the
            // answer that offers nobody a button.
            CompetitionStatus::Draft => self::Upcoming,
            CompetitionStatus::Published => self::ofWindow($competition, $held, $now),
        };
    }

    /**
     * Whether a person can still enter: only `Open`. `Full` is the same
     * window with every slot taken.
     */
    public function acceptsEntries(): bool
    {
        return $this === self::Open;
    }

    /** Whether the signup window is the thing still running down: `Open` or `Full`. */
    public function isInsideWindow(): bool
    {
        return $this === self::Open || $this === self::Full;
    }

    private static function ofWindow(Competition $competition, int $held, CarbonInterface $now): self
    {
        if ($competition->signup_opens_at !== null && $now->lessThan($competition->signup_opens_at)) {
            return self::Upcoming;
        }

        if ($competition->signup_closes_at !== null && ! $now->lessThan($competition->signup_closes_at)) {
            return self::Closed;
        }

        if ($competition->max_entrants !== null && $held >= $competition->max_entrants) {
            return self::Full;
        }

        return self::Open;
    }
}
