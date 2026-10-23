<?php

declare(strict_types=1);

namespace Konventix\Resources\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the picker knows about one place (design §7.4). `Mine` is a booking
 * of the viewer's own registration; `Held` and `Booked` are somebody else's
 * (never *who*); `Unavailable` is blocked or on an unpublished plan.
 *
 * Two reasons a place is not the viewer's to pick get their own words
 * (ADR-0090, D-RES-14), so the picker says *why* instead of "taken":
 * `RowReserved` is a place of a row that a row ticket holds ("Reserved for a
 * row ticket"), `GroupsReserved` a free place of an empty groups-only row,
 * which only a row ticket may take ("Reserved for groups"). Only the picker's
 * availability map produces them; the organiser's plan and the public plan
 * never do.
 */
#[TypeScript]
enum PlaceState: string
{
    case Free = 'free';
    case Mine = 'mine';
    case Held = 'held';
    case Booked = 'booked';
    case Unavailable = 'unavailable';
    case RowReserved = 'row-reserved';
    case GroupsReserved = 'groups-reserved';
}
