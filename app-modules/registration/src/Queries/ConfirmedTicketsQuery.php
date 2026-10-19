<?php

declare(strict_types=1);

namespace Konventix\Registration\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Registration\Concerns\NarrowsToConsoleScope;
use Konventix\Registration\Enums\Permission;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Models\Registration;

/**
 * The confirmed registrations behind the dashboard's "Bestätigte Tickets"
 * and "Verkaufskurve" cards (#514, step-2 addendum §4): status `confirmed`
 * with a `confirmed_at` (set exactly then, by `ConfirmRegistration`), for
 * the brands in argument `[0]` — never beyond the console scope. A
 * cancelled registration keeps its `confirmed_at` but leaves the status,
 * so it is not counted. `Dashboard\ConfirmedTicketsPerBucket` buckets it
 * per day or week; `Dashboard\SalesCurves` narrows it to the brand's next
 * and previous event (the per-event reads use the `(event_id, status)`
 * index).
 *
 * Escapes `BrandScope`: the admin host resolves no brand (ADR-0029).
 *
 * @implements Query<Registration>
 */
final class ConfirmedTicketsQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ViewRegistrations;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];

        return Registration::withoutBrandScope()
            ->whereIn('brand_id', $this->withinScope($actor, $brandIds))
            ->where('status', RegistrationStatus::Confirmed)
            ->whereNotNull('confirmed_at');
    }
}
