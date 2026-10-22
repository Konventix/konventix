<?php

declare(strict_types=1);

namespace Konventix\Resources\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Where a seat's occupant stands in one competition of the event, as the
 * organiser's plan view says it (F3d, D-RES-05) — derived from what
 * Competition publishes and nothing else: the entry's state
 * (`EntrantRegistered`, `EntrantUpdated`, `EntrantCheckedIn`,
 * `EntrantWithdrawn`) and the competition's lifecycle (`CompetitionStarted`,
 * `CompetitionFinished`, `CompetitionCancelled`).
 *
 * - `incomplete` — the team holds a slot with a short roster;
 * - `entered` — the entry stands (Competition's `registered`);
 * - `checked_in` — the desk or the captain checked the team in;
 * - `playing` — the competition is running and the entry is in its field;
 * - `finished` — the competition is over and the entry played it;
 * - `withdrawn` / `disqualified` — the entry left the field, either way;
 * - `cancelled` — the competition will not be played.
 *
 * "Eliminated" is not here: Competition announces no knock-out per entry
 * (standings are its own), so the seat cannot say it without reading the
 * bracket. A person in no competition of the event has no entry at all —
 * "not entered" is the empty list, not a case.
 */
#[TypeScript]
enum SeatCompetitionStatus: string
{
    case Incomplete = 'incomplete';
    case Entered = 'entered';
    case CheckedIn = 'checked_in';
    case Playing = 'playing';
    case Finished = 'finished';
    case Withdrawn = 'withdrawn';
    case Disqualified = 'disqualified';
    case Cancelled = 'cancelled';

    /**
     * The order a seat shows a person's entries in, most current first: the
     * one being played, then the ones still to come, then the ones that are
     * over. The seat's label is the first one's.
     */
    public function rank(): int
    {
        return match ($this) {
            self::Playing => 0,
            self::CheckedIn => 1,
            self::Entered => 2,
            self::Incomplete => 3,
            self::Finished => 4,
            self::Disqualified => 5,
            self::Withdrawn => 6,
            self::Cancelled => 7,
        };
    }
}
