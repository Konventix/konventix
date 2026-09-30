<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Enums;

/**
 * Sponsoring's capability catalogue (ADR-0013, event sponsors design
 * D-SPO-08). Keeping a brand's sponsors and choosing an event's sponsors are
 * two jobs: a brand admin maintains the list once, an event's organizers pick
 * from it for their edition.
 */
enum Permission: string
{
    case ManageSponsors = 'sponsoring.manage-sponsors';
    case SelectEventSponsors = 'sponsoring.select-event-sponsors';
}
