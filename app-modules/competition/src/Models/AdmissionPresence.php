<?php

declare(strict_types=1);

namespace Konventix\Competition\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * Competition's read model of what the door has seen (design §6).
 *
 * `requires_event_check_in` lets a competition demand that every roster
 * member was scanned at the event entrance before the team may be checked in
 * for the tournament. Admission owns that fact; this module may not read its
 * tables (ADR-0004), so `Listeners\ProjectAdmissionPresence` projects it here
 * from Admission's public events and `CheckInEntrant` reads **only** this
 * table.
 *
 * Deliberately not Admission's own presence table: that one was built for the
 * live hub and answers "who is inside right now?". This one answers "has the
 * door ever seen this person at this event?" and is fed from the same public
 * events rather than by reaching across the boundary.
 *
 * The key is the admission's own ULID, assigned from the payload — so no
 * `HasUlids`, this row never mints an id. No factory either: rows exist only
 * through the projection, and a test emits Admission's events instead.
 *
 * From #330 to 0.34.0 the §5.1 gate read this table too. **Since ADR-0085
 * it does not**: `EligibleRegistration::userMayEnter()` asks Platform's
 * `TicketHolding`, which Admission answers from its own rows and which also
 * names the admission an entry locks. What stays here is what that contract
 * cannot answer — which people the door has seen (§6), the holders of an
 * event for the console's person search (`holderIdsQuery()`), the ticket
 * reference the demand export prints (`referencesFor()`), and the tickets a
 * person bought that nobody is named on yet (`unnamedTicketsBoughtBy()`,
 * D-CMP-49) — all of them reads that list or join, where the contract answers
 * one person at a time.
 *
 * @property string $admission_id
 * @property string $brand_id
 * @property string $event_id
 * @property string|null $holder_user_id
 * @property string|null $buyer_user_id who bought it (D-CMP-49), null for a crew badge
 * @property string|null $ticket_reference the guest-facing short reference (XXXX-XXXX), for the demand export
 * @property CarbonImmutable|null $checked_in_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class AdmissionPresence extends Model
{
    use BelongsToBrand;

    protected $table = 'competition_admission_presence';

    protected $primaryKey = 'admission_id';

    public $incrementing = false;

    protected $keyType = 'string';

    /**
     * `brand_id` is absent on purpose: it is never mass-assigned. The
     * projector states it with `forceFill()` from the event payload, which is
     * the only place it may come from (ADR-0010, .ai/rules/models.md).
     */
    protected $fillable = ['admission_id', 'event_id', 'holder_user_id', 'buyer_user_id', 'ticket_reference', 'checked_in_at'];

    /**
     * Which of these people the door has seen at this event, as a set of user
     * ULIDs. One query, whatever the roster size.
     *
     * `withoutBrandScope()` and an explicit brand: this runs from the
     * operator console too, where the scope hardens every brand-owned query
     * to zero rows (ADR-0029) — and a vacuous "nobody was at the door" would
     * turn into a refusal the desk cannot argue with.
     *
     * A person may hold several admissions for one event (a replacement, a
     * second ticket); one scanned admission is enough, which is why this is a
     * set rather than a count.
     *
     * @param  list<string>  $userIds
     * @return list<string>
     */
    public static function seenAtTheDoor(string $brandId, string $eventId, array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        return array_values(array_unique(array_map(strval(...), self::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->whereIn('holder_user_id', array_values(array_unique($userIds)))
            ->whereNotNull('checked_in_at')
            ->pluck('holder_user_id')
            ->all())));
    }

    /**
     * The roster members the door has **not** seen, in roster order — what a
     * refusal names and what the desk list shows as "still outside".
     *
     * @param  list<string>  $userIds
     * @return list<string>
     */
    public static function missingAtTheDoor(string $brandId, string $eventId, array $userIds): array
    {
        $seen = self::seenAtTheDoor($brandId, $eventId, $userIds);

        return array_values(array_filter($userIds, fn (string $userId): bool => ! in_array($userId, $seen, true)));
    }

    /**
     * Whether this person holds a non-revoked admission for the event, as
     * far as this projection knows. **Not the gate** — that is
     * `EligibleRegistration::userMayEnter()` over Platform's `TicketHolding`
     * (ADR-0085); the projection follows Admission's events and only while
     * the module is on for the brand.
     *
     * Holding is enough: `checked_in_at` is not read, because whether the
     * door has seen them is §6's question. A revoked admission has no row, and
     * an unassigned one has no holder, so neither matches.
     *
     * `withoutBrandScope()` and an explicit brand, for the reason
     * `seenAtTheDoor()` gives: queue workers and the operator console
     * (ADR-0029).
     */
    public static function holdsAdmission(string $brandId, string $eventId, string $userId): bool
    {
        return self::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->where('holder_user_id', $userId)
            ->exists();
    }

    /**
     * The tickets of these events this person bought that nobody is named on
     * yet (D-CMP-49): a booking's tickets have no holder until somebody says
     * "this one is mine", so a buyer who never did holds nothing and cannot
     * sign up. One admission per event, the oldest — the one the signup page
     * and the join form offer to assign with Admission's own
     * `admission.holder.store`. A revoked ticket has no row here, so it is
     * never offered; whether Admission still lets the buyer name themselves
     * is Admission's answer when they click.
     *
     * Scoped explicitly, like `holdsAdmission()`.
     *
     * @param  list<string>  $eventIds
     * @return array<string, string> event ULID => admission ULID
     */
    public static function unnamedTicketsBoughtBy(string $brandId, array $eventIds, string $userId): array
    {
        if ($eventIds === []) {
            return [];
        }

        $tickets = [];

        $rows = self::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereIn('event_id', array_values(array_unique($eventIds)))
            ->where('buyer_user_id', $userId)
            ->whereNull('holder_user_id')
            ->orderBy('created_at')
            ->orderBy('admission_id')
            ->get(['event_id', 'admission_id']);

        foreach ($rows as $row) {
            $tickets[(string) $row->event_id] ??= (string) $row->admission_id;
        }

        return $tickets;
    }

    /**
     * The ticket reference each of these people reads out at a desk, by user
     * ULID (D-CMP-45's CSV). A person with several admissions for the event
     * gets the oldest one that has a reference; one with none is left out.
     * Scoped explicitly, like `holdsAdmission()`.
     *
     * @param  list<string>  $userIds
     * @return array<string, string>
     */
    public static function referencesFor(string $brandId, string $eventId, array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $references = [];

        $rows = self::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->whereIn('holder_user_id', array_values(array_unique($userIds)))
            ->whereNotNull('ticket_reference')
            ->orderBy('created_at')
            ->orderBy('admission_id')
            ->get(['holder_user_id', 'ticket_reference']);

        foreach ($rows as $row) {
            $references[(string) $row->holder_user_id] ??= (string) $row->ticket_reference;
        }

        return $references;
    }

    /**
     * The holders of this event's non-revoked admissions, as a subquery for
     * `whereIn('user_id', …)` — the person search's half of the ticket leg
     * (§5.1 addendum). Scoped explicitly, like `holdsAdmission()`.
     *
     * @return Builder<static>
     */
    public static function holderIdsQuery(string $brandId, string $eventId): Builder
    {
        return self::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->whereNotNull('holder_user_id')
            ->select('holder_user_id');
    }

    /**
     * `checked_in_at` is an instant the check-in list and the tests compare;
     * without the cast it came back as the driver's string.
     */
    protected function casts(): array
    {
        return ['checked_in_at' => 'datetime'];
    }
}
