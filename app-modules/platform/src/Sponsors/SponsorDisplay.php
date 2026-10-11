<?php

declare(strict_types=1);

namespace Konventix\Platform\Sponsors;

use Carbon\CarbonInterface;
use Konventix\Platform\Data\SponsorChoiceData;
use Konventix\Platform\Data\SponsorDisplayData;

/**
 * Sponsors as another module may show them (competition sponsors and prizes
 * design D-CSP-04). Platform owns the contract, Sponsoring binds the one
 * implementation, and a module that never reads Sponsoring's tables —
 * Competition's prizes and pages — crosses the boundary with ULIDs and gets
 * display data back (ADR-0004). `NoSponsorDisplay` is the default: without
 * Sponsoring there is nothing to show.
 *
 * Every method takes the brand explicitly and answers nothing for a brand
 * with Sponsoring switched off, so the admin host (no ambient brand) and a
 * brand host get the same answer. Visibility is Sponsoring's D-SPO-04: a
 * sponsor is shown for an event while it is active, or once that event has
 * ended.
 */
interface SponsorDisplay
{
    /**
     * The brand's sponsors for a console picker, by name, inactive ones
     * included.
     *
     * @return list<SponsorChoiceData>
     */
    public function choices(string $brandId): array;

    /**
     * Display data for `$sponsorIds` at `$eventId`, keyed by sponsor id. A
     * sponsor that is unknown, of another brand, hidden by D-SPO-04 or
     * without a logo is absent.
     *
     * @param  list<string>  $sponsorIds
     * @return array<string, SponsorDisplayData>
     */
    public function forIds(string $brandId, string $eventId, array $sponsorIds, CarbonInterface $now): array;

    /**
     * Each competition's visible sponsors in the organizer's order, keyed by
     * competition id. Every requested id is a key; nothing to show is an
     * empty list.
     *
     * @param  list<string>  $competitionIds
     * @return array<string, list<SponsorDisplayData>>
     */
    public function forCompetitions(string $brandId, string $eventId, array $competitionIds, CarbonInterface $now): array;
}
