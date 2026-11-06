<?php

declare(strict_types=1);

namespace Konventix\Admission\Support;

use Konventix\Admission\Data\AdmissionStatsData;
use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Queries\EventAdmissionStatsQuery;
use Konventix\Admission\Stats\EventAdmissionStats;
use Konventix\Platform\Authorization\ActionDispatcher;

/**
 * The event dashboard's admission figures, assembled once for the console's
 * stats endpoint and the token API (#684): the admissions come through
 * `EventAdmissionStatsQuery` for the caller's actor, the numbers are
 * `Stats\EventAdmissionStats`', and "checked in" counts the door's day that
 * covers now.
 */
final class BuildAdmissionStats
{
    public function __construct(private readonly EventAdmissionStats $stats) {}

    public function for(ActionDispatcher $dispatcher, EventSummary $summary): AdmissionStatsData
    {
        $admissions = $dispatcher->query(EventAdmissionStatsQuery::class, $summary->event_id);

        $guests = $this->stats->guestCheckIns(
            $admissions,
            $summary->brand_id,
            LatestAcceptedCheckIn::dayFor($summary->brand_id, $summary->event_id, now()),
        );

        return new AdmissionStatsData(
            counts: $this->stats->stateCounts($admissions),
            total: (clone $admissions)->count(),
            checkedIn: $guests->checkedIn,
            issuedGuests: $guests->issuedGuests,
        );
    }
}
