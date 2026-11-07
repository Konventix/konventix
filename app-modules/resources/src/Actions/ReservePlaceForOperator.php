<?php

declare(strict_types=1);

namespace Konventix\Resources\Actions;

use BackedEnum;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Resources\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Events\PlaceSupplyChanged;
use Konventix\Resources\Events\ResourcesActionRecorded;
use Konventix\Resources\Exceptions\ResourceUnavailableException;
use Konventix\Resources\Models\Resource;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Models\ResourceType;
use Konventix\Resources\Support\SeatRace;

/**
 * An orga reservation (design §7.3, Q7): hold plus confirm in one
 * transaction with holder `operator` and the acting user's id, over the
 * event window like every whole-event booking. No claim, no registration.
 *
 * Reserving an occupied place fails through the exclusion constraint —
 * `HoldResourceBooking` lets the database refuse and raises
 * `ResourceUnavailableException`; nothing here checks first (ADR-0020). A
 * blocked place may be reserved: blocking keeps registrants off it, which
 * is exactly when the orga wants it. A removed place may not.
 *
 * This transaction nests `HoldResourceBooking`'s own exactly the way
 * `AssignPlacesToRegistration`'s does, so a genuine `40P01` reaches this
 * method as Laravel's `DeadlockException` (a `PDOException`, not a
 * `QueryException` — see `AssignPlacesToRegistration`'s class docblock for
 * the mechanism) rather than through `HoldResourceBooking`'s own
 * `QueryException`-only catch. Both that and a raw `QueryException` a
 * differently-nested caller could still produce are normalised here to this
 * Action's own contract exception, `ResourceUnavailableException`, so an
 * operator reserving a seat someone else is buying at that instant gets the
 * same clean refusal `ResourceUnavailableException` already gives for the
 * sequential case — never an uncaught crash.
 *
 * A successful reservation also consumes one unit of the category's
 * Registration quota, exactly as a sale would (design §12b/#282):
 * `PlaceSupplyChanged` fires with `reason: reserved`, `direction: consumed`.
 *
 * `book-on-behalf` on the place's brand (R15), checked by the dispatcher.
 */
final class ReservePlaceForOperator implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;

    public function __construct(
        private readonly HoldResourceBooking $hold,
        private readonly ConfirmResourceBooking $confirm,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::BookOnBehalf;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function handle(Resource $place, ?string $actorUserId): ResourceBooking
    {
        if ($place->trashed()) {
            throw ValidationException::withMessages(['placeId' => [__('This place was removed from the plan.')]]);
        }

        return DB::transaction(function () use ($place, $actorUserId): ResourceBooking {
            $type = ResourceType::withoutBrandScope()->whereKey($place->resource_type_id)->firstOrFail();
            $window = ResourceEventWindow::forEvent($place->brand_id, $type->event_id);

            if ($window === null) {
                throw ValidationException::withMessages(['placeId' => [__('The event window is not projected yet; run event:replay-details.')]]);
            }

            try {
                $booking = $this->hold->handle(
                    resource: $place,
                    holderType: ResourceBooking::HOLDER_OPERATOR,
                    holderId: $actorUserId,
                    startsAt: $window->starts_at,
                    endsAt: $window->ends_at,
                    quantity: 1,
                );

                $confirmed = $this->confirm->handle($booking);

                $event = new PlaceSupplyChanged(
                    changeId: (string) Str::ulid(),
                    brandId: $place->brand_id,
                    eventId: $type->event_id,
                    resourceTypeId: $type->id,
                    reason: 'reserved',
                    direction: 'consumed',
                    places: 1,
                );

                // At the outermost commit, as the actor and under the brand
                // that are ambient here (R13); a console request usually has
                // no brand, and AfterCommit then leaves the context alone.
                AfterCommit::dispatch($event);
                ResourcesActionRecorded::dispatch('resources.place-reserved', (string) $place->getKey(), $place->brand_id, ['event_id' => $type->event_id, 'ref' => (string) ($place->ref ?? $place->label)]);

                return $confirmed;
            } catch (DeadlockException) {
                throw ResourceUnavailableException::alreadyBooked($place->id);
            } catch (QueryException $exception) {
                if (SeatRace::isRaceFailure($exception)) {
                    throw ResourceUnavailableException::alreadyBooked($place->id);
                }

                throw $exception;
            }
        });
    }
}
