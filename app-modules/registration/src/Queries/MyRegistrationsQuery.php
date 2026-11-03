<?php

declare(strict_types=1);

namespace Konventix\Registration\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;
use Konventix\Registration\Models\Registration;

/**
 * The signed-in registrant's own registrations on this brand (addendum
 * §2.3). A participant read (spec D2): `Capability::Authenticated`, and the
 * row rule is the builder — only rows whose `registrant_user_id` is the
 * actor, under the ordinary brand scope (ADR-0010). Somebody else's
 * registration and another brand's are simply absent, so the controller's
 * `firstOrFail()` answers 404 for both (R4, §5 #1). An actor that is not a
 * person owns no registrations.
 *
 * The list leaves out abandoned checkouts (D-CHK-05): a spot the buyer
 * never paid for, ended by the cart, is not something they registered for.
 * A lookup by id still finds them — a link to one must not turn into a
 * false "not found".
 *
 * Optional first argument: one registration's id. The type and this
 * module's event summary come eager-loaded — the list and the page name
 * both, and a page costs two keyed reads however long the list.
 *
 * @implements Query<Registration>
 */
final class MyRegistrationsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        if ($actor->type !== ActorType::User) {
            return Registration::query()->whereKey([]);
        }

        $query = Registration::query()
            ->where('registrant_user_id', $actor->id)
            ->with(['registrationType', 'eventSummary']);

        $registrationId = $arguments[0] ?? null;

        if (is_string($registrationId)) {
            $query->whereKey($registrationId);
        } else {
            $query->withoutAbandonedCheckout();
        }

        return $query;
    }
}
