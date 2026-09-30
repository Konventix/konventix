<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Providers;

use Konventix\Platform\Modules\ModuleServiceProvider;
use Konventix\Platform\Permissions\DefaultRole;
use Konventix\Sponsoring\Enums\Permission;

/**
 * Registers everything this module owns. Registration is unconditional and
 * happens at boot; whether the module is *active* is a per-brand Pennant gate
 * applied at four points — routes, navigation, UI slots, listeners (ADR-0003).
 *
 * Never move any of this wiring into a central provider.
 */
class SponsoringServiceProvider extends ModuleServiceProvider
{
    /**
     * The module's Pennant feature name and route-middleware key.
     */
    public static function moduleName(): string
    {
        return 'sponsoring';
    }

    /**
     * D-SPO-08, ADR-0045: two starting points per brand. The spec asks for
     * `select-event-sponsors` on "event orga roles"; a default role may
     * only carry its own module's capabilities (`DefaultRole::of()`
     * refuses anything else) and Event ships none — Agenda's situation
     * exactly, answered the same way: a small role an operator hands to an
     * event organizer. Brand Admin is `everything` and holds both already.
     * Materialised on activation and by `permissions:sync`; Platform
     * appends console entry.
     *
     * @return list<DefaultRole>
     */
    public function defaultRoles(): array
    {
        return [
            DefaultRole::of('sponsoring.sponsor-manager', 'Sponsor Manager', ...Permission::cases()),
            DefaultRole::of('sponsoring.event-sponsors', 'Event Sponsors', Permission::SelectEventSponsors),
        ];
    }
}
