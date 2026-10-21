<?php

declare(strict_types=1);

namespace Konventix\Admission\Support;

use Illuminate\Database\Eloquent\Collection;
use Konventix\Admission\Data\InviteStateData;
use Konventix\Admission\Data\ManagedAdmissionData;
use Konventix\Admission\Data\TicketManagerData;
use Konventix\Admission\Data\TicketSeatData;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\AdmissionClaimLink;
use Konventix\Admission\Models\AdmissionSeat;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\Person;
use Konventix\Admission\Queries\BoughtRegistrationAdmissionsQuery;
use Konventix\Admission\Tokens\ClaimLinkUrl;
use Konventix\Messaging\Sending\ResolveBrandTimezone;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\OperatorDateTimeFormat;

/**
 * The ticket manager's rows for one registration (#292 §4.4), built for
 * the `registration.mine.show` slot. A fixed handful of queries for the
 * whole panel — admissions, people, live links, accepted check-ins, seats
 * and the ticket locks (ADR-0085) — never one per row:
 * `Model::shouldBeStrict()` is on and an N+1 here would be one per ticket
 * of a group booking.
 *
 * Null when the registration granted no admissions, or every one has been
 * revoked: the panel then renders nothing rather than an empty heading.
 *
 * The admissions come through `BoughtRegistrationAdmissionsQuery` for the
 * request's own user (ADR-0015 step 2): the panel lists what the viewer
 * bought, and nothing without a signed-in person.
 */
final class BuildTicketManager
{
    public function __construct(
        private readonly ActionDispatcher $dispatcher,
        private readonly ClaimLinkUrl $links,
        private readonly OperatorDateTimeFormat $dates,
        private readonly ResolveBrandTimezone $brandTimezone,
    ) {}

    public function handle(string $registrationId, string $viewerUserId): ?TicketManagerData
    {
        if (! $this->dispatcher->canQuery(BoughtRegistrationAdmissionsQuery::class)) {
            return null;
        }

        /** @var Collection<int, Admission> $admissions */
        $admissions = $this->dispatcher->query(BoughtRegistrationAdmissionsQuery::class, $registrationId)
            ->orderBy('created_at')
            ->get();

        if ($admissions->isEmpty()) {
            return null;
        }

        $ids = $admissions->pluck('id')->all();

        // Handles, not names (ADR-0065): the page prints `@username`.
        $people = Person::query()
            ->whereIn('id', $admissions->pluck('holder_user_id')->filter()->unique()->all())
            ->pluck('username', 'id');

        $links = AdmissionClaimLink::query()
            ->whereIn('admission_id', $ids)
            ->whereNull('claimed_at')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->get()
            ->keyBy('admission_id');

        $checkedIn = CheckIn::query()
            ->whereIn('admission_id', $ids)
            ->standing()
            ->pluck('admission_id')
            ->flip();

        $seats = AdmissionSeat::query()
            ->whereIn('admission_id', $ids)
            ->get()
            ->keyBy('admission_id');

        $brandId = $admissions->first()->brand_id;
        $locks = AdmissionLocks::dataFor($brandId, array_values(array_map('strval', $ids)));
        $zone = $this->brandTimezone->handle($brandId);

        $rows = $admissions->map(function (Admission $admission) use ($people, $links, $checkedIn, $seats, $locks, $zone, $viewerUserId): ManagedAdmissionData {
            /** @var AdmissionClaimLink|null $link */
            $link = $links->get($admission->id);
            /** @var AdmissionSeat|null $seat */
            $seat = $seats->get($admission->id);

            return new ManagedAdmissionData(
                id: $admission->id,
                role: $admission->role,
                state: $admission->state->value,
                holderUserId: $admission->holder_user_id,
                holderUsername: $admission->holder_user_id === null ? null : ($people->get($admission->holder_user_id) ?? null),
                isSelf: $admission->holder_user_id === $viewerUserId,
                checkedIn: $checkedIn->has($admission->id),
                invite: $link === null ? null : new InviteStateData(
                    intendedEmail: $link->intended_email,
                    expiresAt: $this->dates->dateTime($link->expires_at, $zone),
                    url: $this->links->urlFor($link),
                ),
                seat: $seat === null ? null : new TicketSeatData(
                    bookingId: $seat->booking_id,
                    placeRef: $seat->place_ref,
                    placeLabel: $seat->place_label,
                ),
                locks: $locks[$admission->id] ?? [],
            );
        })->values()->all();

        return new TicketManagerData(
            registrationId: $registrationId,
            ticketCount: count($rows),
            holdsOne: $admissions->contains(fn (Admission $admission): bool => $admission->holder_user_id === $viewerUserId),
            admissions: $rows,
        );
    }
}
