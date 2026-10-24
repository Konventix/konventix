<?php

declare(strict_types=1);

namespace Konventix\Event\Enums;

/**
 * The event's lifecycle state (SPEC.md "Event lifecycle").
 *
 * Transitions are modelled as Actions in `src/Actions/`, each guarding which
 * states it may legally start from. `Cancelled` is a first-class transition
 * with a reason code, not a soft delete.
 *
 * `Announced` is reached by `AnnounceEvent` and `Running` by `StartEvent`;
 * `ConcludeEvent` leaves `Running`, and — once the event's end has passed —
 * `Published` and `Announced` too (D-EVT-17).
 */
enum EventLifecycleState: string
{
    case Draft = 'draft';
    case Announced = 'announced';
    case Published = 'published';
    case Running = 'running';
    case Concluded = 'concluded';
    case Archived = 'archived';
    case Cancelled = 'cancelled';
}
