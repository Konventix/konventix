<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Admission;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Database\Seeders\Demo\Showcase\Persona;
use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcasePhase;
use Database\Seeders\Demo\Showcase\ShowcaseStage;
use Illuminate\Support\Collection;
use Konventix\Admission\Actions\AssignHolder;
use Konventix\Admission\Actions\ClaimAdmission;
use Konventix\Admission\Actions\IssueAdmissionClaimLink;
use Konventix\Admission\Actions\SendClaimLink;
use Konventix\Admission\Actions\UnassignHolder;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Exceptions\AdmissionLockedException;
use Konventix\Admission\Exceptions\ClaimLinkNotClaimableException;
use Konventix\Admission\Exceptions\EventClosedException;
use Konventix\Admission\Exceptions\HolderChangeRefusedException;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\AdmissionClaimLink;
use Konventix\Admission\Models\RegistrationSummary;
use Konventix\Identity\Models\User;
use RuntimeException;

/**
 * Who holds which ticket (SC-A2), through the ticket manager's own Actions:
 * the buyer names themselves (`AssignHolder` as the manager, "Das ist
 * meins"), invites by address (`IssueAdmissionClaimLink` bound to the
 * member's address, `SendClaimLink`) or by bearer link, the member claims
 * (`ClaimAdmission`), and the buyer takes a ticket back (`UnassignHolder`).
 * Never a third person named directly: that is what the invitation is for
 * (#292 §12 point 4).
 *
 * - `Sales` (and again in `Live`, for tickets sold on site): every order's
 *   buyer holds its first ticket, unless they already hold one at the event.
 * - `Entries`: the remaining tickets of a multi-ticket order go to members
 *   who have none at the event yet, at most {@see self::FRIENDS_PER_ORDER}
 *   per order. Ben's "10er Reihe" (Vorverkauf and Live) gets
 *   {@see self::CLAN_MEMBERS} clan members and {@see self::OPEN_INVITES}
 *   open invitations, one mailed to an address and one bearer link; at the
 *   Vorverkauf one member's ticket was taken back first and the invitation
 *   went to somebody else (the self-service holder change). The Rückblick
 *   carries a take-back and a new claimant in its history, before `Close`
 *   locks it (ADR-0092).
 *
 * Invitations to the current editions are mailed (Mailpit on staging); the
 * past editions' friends got a bearer link, so no mail goes out dated two
 * years back. Past editions are written under the travelled clock: a buyer
 * names themselves minutes after the purchase, friends claim inside the
 * `Entries` window, and only members who existed back then are invited.
 */
final class ShowcaseHolders
{
    /** Ticketing's row ticket (STORY.md, the interfaces table). */
    public const string ROW_TICKET = '10er Reihe';

    public const int CLAN_MEMBERS = 5;

    public const int OPEN_INVITES = 2;

    /** How many friends one buyer brings at most; the rest stays unnamed. */
    public const int FRIENDS_PER_ORDER = 5;

    /** @var list<class-string<RuntimeException>> the ticket manager's own refusals */
    private const array REFUSALS = [
        HolderChangeRefusedException::class,
        AdmissionLockedException::class,
        EventClosedException::class,
        ClaimLinkNotClaimableException::class,
    ];

    /**
     * Every order's buyer holds its first ticket. Idempotent: an order with a
     * holder or a live invitation is left alone.
     */
    public function nameBuyers(ShowcaseEvent $showcase, ShowcaseContext $context, ShowcasePhase $phase): void
    {
        $orders = $this->orders($showcase);
        $invited = $this->invitedAdmissionIds($orders);
        $holding = $this->holderIds($showcase);

        foreach ($orders as $admissions) {
            $first = $admissions->first();
            $buyer = $first?->buyer_user_id;

            if ($first === null || $buyer === null || isset($holding[$buyer])) {
                continue;
            }

            if ($admissions->contains(fn (Admission $admission): bool => $admission->holder_user_id !== null || isset($invited[$admission->getKey()]))) {
                continue;
            }

            $this->attempt($context, "naming the buyer of {$first->getKey()}", fn () => $context->clock()->at(
                $this->after($showcase, $phase, $first->created_at, 7),
                fn () => $context->as('admission')->dispatch(AssignHolder::class, $first, $buyer, AssignHolder::ACTOR_MANAGER, $buyer),
            ));
            $holding[$buyer] = true;
        }
    }

    /**
     * The other tickets of multi-ticket orders, Ben's row and the take-back.
     */
    public function invite(ShowcaseEvent $showcase, ShowcaseContext $context): void
    {
        $orders = $this->orders($showcase);

        if ($orders->isEmpty()) {
            return;
        }

        $friends = $this->freeMembers($showcase, $context);
        $benRow = in_array($showcase->stage, [ShowcaseStage::Presale, ShowcaseStage::Live], true)
            ? $this->benRowOrderId($orders, $context)
            : null;

        if (in_array($showcase->stage, [ShowcaseStage::Presale, ShowcaseStage::Live], true) && $benRow === null) {
            $context->note("admission: {$showcase->event->slug} Ben's row skipped, Ticketing's {$this->rowTicketLabel()} order of Ben missing.");
        }

        $invited = $this->invitedAdmissionIds($orders);
        $open = $orders->map(fn (Collection $admissions): Collection => $admissions
            ->filter(fn (Admission $admission): bool => $admission->holder_user_id === null && ! isset($invited[$admission->getKey()]))
            ->values());
        $planned = max(2, $open->except(array_filter([$benRow]))->sum(fn (Collection $admissions): int => min($admissions->count(), self::FRIENDS_PER_ORDER)) + 3);
        $step = 0;

        if ($benRow !== null) {
            $this->benRow($showcase, $context, $open->get($benRow, collect()), $friends);
        }

        $firstHandOver = null;

        foreach ($open as $registrationId => $admissions) {
            $buyer = $orders->get($registrationId)?->first()?->buyer_user_id;

            if ($registrationId === $benRow || $buyer === null) {
                continue;
            }

            foreach ($admissions->take(self::FRIENDS_PER_ORDER) as $admission) {
                $friend = $friends->shift();

                if ($friend === null) {
                    $context->note("admission: {$showcase->event->slug} ran out of members without a ticket; the rest of the multi-ticket orders stays unnamed.");

                    break 2;
                }

                $moment = $showcase->spread(ShowcasePhase::Entries, $step++, $planned);
                $this->handOver($showcase, $context, $admission, $buyer, $friend, bound: ! $showcase->isPast(), moment: $moment);
                $firstHandOver ??= [$admission, $buyer, $moment];
            }
        }

        if ($showcase->stage === ShowcaseStage::Concluded) {
            $this->takeBackFromFriend($showcase, $context, $firstHandOver, $friends);
        }
    }

    /**
     * Ben's "10er Reihe": Ben named himself at the sale; five clan members
     * claim mailed invitations; at the Vorverkauf the next one claims too and
     * gives it back (Ben takes the ticket back), and its invitation then goes
     * to another member, still open; one bearer link is open; the rest of the
     * row is unnamed.
     *
     * @param  Collection<int, Admission>  $open  the row's tickets without holder and invitation
     * @param  Collection<int, User>  $friends
     */
    private function benRow(ShowcaseEvent $showcase, ShowcaseContext $context, Collection $open, Collection $friends): void
    {
        $ben = $context->persona(Persona::Ben)->getKey();
        $tickets = $open->values();

        foreach ($tickets->splice(0, self::CLAN_MEMBERS) as $admission) {
            $member = $friends->shift();

            if ($member === null) {
                $context->note("admission: {$showcase->event->slug} Ben's row has fewer than ".self::CLAN_MEMBERS.' clan members, no member without a ticket left.');

                return;
            }

            $this->handOver($showcase, $context, $admission, $ben, $member, bound: true, moment: null);
        }

        $mailed = $tickets->shift();

        if ($mailed !== null && $showcase->stage === ShowcaseStage::Presale && ($leaving = $friends->shift()) !== null) {
            // The holder change: a member claimed, could not come after all,
            // and Ben took the ticket back to invite somebody else.
            $this->handOver($showcase, $context, $mailed, $ben, $leaving, bound: true, moment: null);
            $this->attempt($context, "Ben's take-back", fn () => $context->as('admission')->dispatch(
                UnassignHolder::class,
                $mailed->refresh(),
                UnassignHolder::ACTOR_MANAGER,
                $ben,
                UnassignHolder::REASON_MANAGER,
            ));
        }

        if ($mailed !== null && ($invitee = $friends->shift()) !== null) {
            $this->attempt($context, "Ben's open invitation", function () use ($context, $mailed, $ben, $invitee): void {
                $link = $context->as('admission')->dispatch(IssueAdmissionClaimLink::class, $mailed->refresh(), $invitee->email);
                $context->as('admission')->dispatch(SendClaimLink::class, $link, $mailed, $ben);
            });
        }

        $bearer = $tickets->shift();

        if ($bearer !== null) {
            $this->attempt($context, "Ben's bearer link", fn () => $context->as('admission')->dispatch(IssueAdmissionClaimLink::class, $bearer, null));
        }

        if ($mailed === null || $bearer === null) {
            $context->note("admission: {$showcase->event->slug} Ben's row has too few tickets for ".self::OPEN_INVITES.' open invitations.');
        }
    }

    /**
     * The Rückblick's take-back: the first friend who claimed a ticket gave it
     * back a day later, the buyer took it back and another member claimed it.
     *
     * @param  array{Admission, string, CarbonImmutable|null}|null  $handOver
     * @param  Collection<int, User>  $friends
     */
    private function takeBackFromFriend(ShowcaseEvent $showcase, ShowcaseContext $context, ?array $handOver, Collection $friends): void
    {
        $next = $friends->shift();

        if ($handOver === null || $next === null) {
            $context->note("admission: {$showcase->event->slug} take-back skipped, no multi-ticket order or no member left.");

            return;
        }

        [$admission, $buyer, $claimedAt] = $handOver;
        $takenBackAt = ($claimedAt ?? CarbonImmutable::now())->addDay();
        $window = $showcase->windowFor(ShowcasePhase::Entries);

        if ($window !== null) {
            $takenBackAt = $takenBackAt->min($window[1]);
        }

        $this->attempt($context, 'the Rückblick take-back', fn () => $context->clock()->at($takenBackAt, fn () => $context->as('admission')->dispatch(
            UnassignHolder::class,
            $admission->refresh(),
            UnassignHolder::ACTOR_MANAGER,
            $buyer,
            UnassignHolder::REASON_MANAGER,
        )));

        $this->handOver($showcase, $context, $admission->refresh(), $buyer, $next, bound: false, moment: $takenBackAt->addHours(2));
    }

    /**
     * An invitation and its claim. A bound one is mailed to the member's
     * address and claimed with it; a bearer link is claimed by whoever holds
     * it. A past edition's friend claims three hours after the invitation.
     */
    private function handOver(ShowcaseEvent $showcase, ShowcaseContext $context, Admission $admission, string $buyer, User $friend, bool $bound, ?CarbonInterface $moment): void
    {
        $email = $bound ? $friend->email : null;

        $this->attempt($context, "handing {$admission->getKey()} to {$friend->username}", function () use ($showcase, $context, $admission, $buyer, $friend, $email, $moment): void {
            /** @var AdmissionClaimLink $link */
            $link = $context->clock()->at($showcase->isPast() ? $moment : null, function () use ($context, $admission, $buyer, $email): AdmissionClaimLink {
                $link = $context->as('admission')->dispatch(IssueAdmissionClaimLink::class, $admission, $email);

                if ($email !== null) {
                    $context->as('admission')->dispatch(SendClaimLink::class, $link, $admission, $buyer);
                }

                return $link;
            });

            $context->clock()->at(
                $showcase->isPast() && $moment !== null ? CarbonImmutable::instance($moment)->addHours(3) : null,
                fn () => $context->as('admission')->dispatch(ClaimAdmission::class, $link->getKey(), $friend->getKey(), $email),
            );
        });
    }

    /**
     * The event's orders: its registration-derived, valid tickets, grouped by
     * registration, oldest first, each order's tickets in issue order.
     *
     * @return Collection<string, Collection<int, Admission>>
     */
    private function orders(ShowcaseEvent $showcase): Collection
    {
        /** @var Collection<string, Collection<int, Admission>> */
        return Admission::query()
            ->where('event_id', $showcase->event->getKey())
            ->whereNotNull('registration_id')
            ->whereIn('state', [AdmissionState::Issued, AdmissionState::Assigned])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->groupBy('registration_id');
    }

    /**
     * @param  Collection<string, Collection<int, Admission>>  $orders
     * @return array<string, true> ids of tickets with a live invitation
     */
    private function invitedAdmissionIds(Collection $orders): array
    {
        $ids = $orders->flatten(1)->map(fn (Admission $admission): string => $admission->getKey())->all();

        if ($ids === []) {
            return [];
        }

        return array_fill_keys(AdmissionClaimLink::query()
            ->whereIn('admission_id', $ids)
            ->whereNull('claimed_at')
            ->whereNull('revoked_at')
            ->pluck('admission_id')
            ->all(), true);
    }

    /**
     * @return array<string, true> everybody holding a ticket of the event
     */
    private function holderIds(ShowcaseEvent $showcase): array
    {
        return array_fill_keys(Admission::query()
            ->where('event_id', $showcase->event->getKey())
            ->whereNotNull('holder_user_id')
            ->whereIn('state', [AdmissionState::Issued, AdmissionState::Assigned])
            ->pluck('holder_user_id')
            ->all(), true);
    }

    /**
     * Members who neither hold nor bought a ticket of the event, and who
     * already existed when the phase began (the members of the past editions'
     * sales, ShowcaseContext::members()). Oldest last, so the friends of an
     * order are the newer members and the long-standing ones stay free for
     * Ticketing's own buyers.
     *
     * @return Collection<int, User>
     */
    private function freeMembers(ShowcaseEvent $showcase, ShowcaseContext $context): Collection
    {
        $taken = Admission::query()
            ->where('event_id', $showcase->event->getKey())
            ->get(['holder_user_id', 'buyer_user_id'])
            ->flatMap(fn (Admission $admission): array => array_filter([$admission->holder_user_id, $admission->buyer_user_id]))
            ->flip();
        $existedBy = $showcase->momentFor(ShowcasePhase::Entries) ?? $context->clock()->realNow();

        return $context->members()
            ->filter(fn (User $member): bool => ! $taken->has($member->getKey())
                && $member->created_at !== null
                && $member->created_at->lessThanOrEqualTo($existedBy))
            ->reverse()
            ->values();
    }

    /**
     * @param  Collection<string, Collection<int, Admission>>  $orders
     */
    private function benRowOrderId(Collection $orders, ShowcaseContext $context): ?string
    {
        $ben = $context->persona(Persona::Ben)->getKey();
        $bensOrders = $orders->filter(fn (Collection $admissions): bool => $admissions->first()?->buyer_user_id === $ben)->keys()->all();

        if ($bensOrders === []) {
            return null;
        }

        $id = RegistrationSummary::query()
            ->whereIn('registration_id', $bensOrders)
            ->where('type_name', self::ROW_TICKET)
            ->value('registration_id');

        return is_string($id) ? $id : null;
    }

    /**
     * A moment shortly after `$after` inside the phase's window for a past
     * edition; null (the real clock) for every other one.
     */
    private function after(ShowcaseEvent $showcase, ShowcasePhase $phase, ?CarbonInterface $after, int $minutes): ?CarbonImmutable
    {
        $window = $showcase->windowFor($phase);

        if ($window === null) {
            return null;
        }

        $moment = $after === null ? $window[0] : CarbonImmutable::instance($after)->addMinutes($minutes);

        return $moment->max($window[0])->min($window[1]);
    }

    private function rowTicketLabel(): string
    {
        return '"'.self::ROW_TICKET.'"';
    }

    /**
     * Runs one holder change and turns the ticket manager's own refusal into
     * a note: one refused ticket must not end the run.
     */
    private function attempt(ShowcaseContext $context, string $what, Closure $write): void
    {
        try {
            $write();
        } catch (RuntimeException $refusal) {
            if (! in_array($refusal::class, self::REFUSALS, true)) {
                throw $refusal;
            }

            $context->note("admission: {$what} refused: {$refusal->getMessage()}");
        }
    }
}
