<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Ticketing;

use Carbon\CarbonImmutable;
use Database\Seeders\Demo\Showcase\Persona;
use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcasePhase;
use Database\Seeders\Demo\Showcase\ShowcaseStage;
use Illuminate\Support\Collection;
use Konventix\Commerce\Actions\CancelUnpaidOrder;
use Konventix\Commerce\Actions\RaiseDunningLevel;
use Konventix\Commerce\Actions\RefundOrder;
use Konventix\Commerce\Enums\RefundReason;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Settlement\InvoiceRoute;
use Konventix\Commerce\Settlement\SettlementInstructions;
use Konventix\Commerce\Settlement\SettlementProviders;
use Konventix\Identity\Models\User;
use Konventix\Registration\Actions\AmendRegistration;
use Konventix\Registration\Actions\ApproveRegistration;
use Konventix\Registration\Actions\JoinWaitlist;
use Konventix\Registration\Actions\RejectRegistration;
use Konventix\Registration\Data\GrantData;
use Konventix\Registration\Data\SubmitRegistrationData;
use Konventix\Registration\Enums\GrantKind;
use Konventix\Registration\Models\InvitationToken;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Resources\Actions\MoveRowClaim;
use LogicException;

/**
 * People buying and signing up (the `Sales` phase), per STORY.md stage,
 * through the buyer's real path ({@see TicketingCheckout}): registrations,
 * cart checkouts, transfers booked by the orga, payments at the door left
 * for `Live`, crew approvals, sponsor invoices, coupons, the presale's
 * overdue and dunned orders, Ben's row tickets.
 *
 * Past events are sold over their sales window (S − 30 days … S − 1 day,
 * {@see ShowcaseEvent::spread()}), the live edition over the month before
 * its doors opened (it was published then, SC0), every other event on the
 * real clock. The presale is the exception: its early-bird sale ended a
 * week before the run and its seat ticket has been on sale since, so those
 * orders are dated in the four weeks before the run — which is what makes
 * one transfer overdue and Emil's Rechnung dunned. (SC0 publishes the
 * presale at the run; the dates of its orders say the sale began earlier.)
 *
 * Only members who had joined by then buy (`ShowcaseContext::members()` is
 * oldest first; a past event uses the members that existed, SC0).
 */
final class TicketingSales
{
    /** Days between an order and the orga booking its transfer. */
    private const int BOOKED_AFTER_DAYS = 2;

    public function __construct(
        private readonly TicketingCheckout $checkout,
        private readonly TicketingPrerequisites $prerequisites,
    ) {}

    public function seed(ShowcaseEvent $showcase, ShowcaseContext $context): void
    {
        match ($showcase->stage) {
            ShowcaseStage::Archived => $this->pastEvent($showcase, $context, members: $context->members()->take(24), seats: 4, onSite: 1, refund: false, visits: 4, crew: 3, personas: [Persona::Anna]),
            ShowcaseStage::Concluded => $this->pastEvent($showcase, $context, members: $context->members()->take(126), seats: 10, onSite: 2, refund: true, visits: 16, crew: 8, personas: [Persona::Anna, Persona::Ben, Persona::David]),
            ShowcaseStage::Live => $this->live($showcase, $context),
            ShowcaseStage::Presale => $this->presale($showcase, $context),
            ShowcaseStage::Cancelled => $this->cancelled($showcase, $context),
            ShowcaseStage::Announced, ShowcaseStage::Planning => null,
        };
    }

    /**
     * How many seats a buyer takes on one order: mostly one, every third
     * buyer brings friends (Live allows up to four).
     */
    public static function seatsFor(int $index, int $max): int
    {
        return match (true) {
            $index % 3 !== 2 => 1,
            $max >= 3 && $index % 6 === 5 => 3,
            default => min(2, $max),
        };
    }

    /**
     * A past edition: seats paid by transfer (some for friends too, one
     * refunded before the event), a few paid at the door during `Live`,
     * day visitors and crew applications decided in the week after.
     *
     * @param  Collection<int, User>  $members
     * @param  list<Persona>  $personas
     */
    private function pastEvent(ShowcaseEvent $showcase, ShowcaseContext $context, Collection $members, int $seats, int $onSite, bool $refund, int $visits, int $crew, array $personas): void
    {
        $seat = $this->type($showcase, TicketingNames::TYPE_SEAT);
        $max = $seat->maxQuantityPerRegistration();
        $buyers = collect(array_map(fn (Persona $persona): User => $context->persona($persona), $personas))
            ->concat($members->take($seats))
            ->values();
        $total = $buyers->count() + $onSite;

        foreach ($buyers as $index => $buyer) {
            $this->paidSeat($context, $showcase, $seat, $buyer, $this->moment($showcase, $index, $total), quantity: self::seatsFor($index, $max));
        }

        foreach ($members->slice($seats, $onSite)->values() as $index => $buyer) {
            $this->atTheDoor($context, $seat, $buyer, $this->moment($showcase, $buyers->count() + $index, $total));
        }

        $next = $seats + $onSite;

        if ($refund && $members->has($next)) {
            // One buyer could not come after all and got the money back.
            $order = $this->paidSeat($context, $showcase, $seat, $members[$next], $this->moment($showcase, 1, $total));
            $this->refund($context, $order, $this->moment($showcase, $total - 2, $total), RefundReason::CustomerRequest, 'Kann leider nicht kommen, Erstattung per Überweisung.');
            $next++;
        }

        $this->visits($context, $showcase, $members->slice($next, $visits)->values());
        // Everything decided long before the doors opened: one turned away.
        $this->crew($context, $showcase, $members->slice($next + $visits, $crew)->values(), approve: $crew - 1, reject: 1);
    }

    /**
     * The live edition's sales over the month before it opened: seats paid
     * by transfer (Anna's and David's among them), three to pay at the
     * door, two clans with a row (Ben's moved to "Reihe C1"), the day
     * visitors sold out with three more on the waiting list (`Live` frees
     * one place for the first of them), crew.
     */
    private function live(ShowcaseEvent $showcase, ShowcaseContext $context): void
    {
        $seat = $this->type($showcase, TicketingNames::TYPE_SEAT);
        $visit = $this->type($showcase, TicketingNames::TYPE_VISIT);
        $members = $this->membersJoinedBy($context, $showcase->startsAt()->subDays(31), skip: 10);
        $max = $seat->maxQuantityPerRegistration();
        $paid = 16;
        $atTheDoor = 3;

        $buyers = collect([$context->persona(Persona::Anna), $context->persona(Persona::David)])
            ->concat($members->take($paid))
            ->values();
        $total = $buyers->count() + $atTheDoor;

        foreach ($buyers as $index => $buyer) {
            $this->paidSeat($context, $showcase, $seat, $buyer, $this->moment($showcase, $index, $total), quantity: $index < 2 ? 1 : self::seatsFor($index, $max));
        }

        foreach ($members->slice($paid, $atTheDoor)->values() as $index => $buyer) {
            $this->atTheDoor($context, $seat, $buyer, $this->moment($showcase, $buyers->count() + $index, $total));
        }

        $rest = $members->slice($paid + $atTheDoor)->values();
        $this->rows($context, $showcase, $rest->first(), TicketingNames::BEN_ROW_LIVE);

        $visitors = (int) $visit->quotas()->sum('capacity');
        $this->visits($context, $showcase, $rest->slice(1, $visitors)->values(), single: true);

        // Sold out: the next three queue for a place (D-REG-12).
        foreach ($rest->slice(1 + $visitors, 3)->values() as $index => $member) {
            $this->clock($context, $showcase->startsAt()->subDays(3 - $index), fn () => $context->as('registration')->dispatch(
                JoinWaitlist::class,
                $visit,
                (string) $member->getKey(),
                new SubmitRegistrationData(organizationName: null, billingRecipientName: null, billingEmail: null, acceptedLegalTexts: true),
            ));
        }

        $this->crew($context, $showcase, $rest->slice(4 + $visitors, 14)->values(), approve: 12, reject: 1);
    }

    /**
     * The main practice event. Early bird over (sold in the three weeks
     * before the run: paid, one transfer overdue, one cancelled unpaid,
     * Emil's on a Rechnung that is overdue and dunned), the seat ticket on
     * sale (Anna and David paid, Emil waiting for his transfer, a coupon
     * redeemed, seats for friends, one to pay at the door, one refunded),
     * two clans with a row (Ben's on "Reihe B1"), day visitors, crew
     * applications, the sponsors' invoices.
     */
    private function presale(ShowcaseEvent $showcase, ShowcaseContext $context): void
    {
        $now = $context->clock()->startedAt();
        $earlyBird = $this->type($showcase, TicketingNames::TYPE_EARLY_BIRD);
        $seat = $this->type($showcase, TicketingNames::TYPE_SEAT);
        $members = $this->membersJoinedBy($context, $now->subDays(29), skip: 30);

        // The early bird, four weeks to nine days ago.
        $earlyBuyers = $members->take(8)->values();

        foreach ($earlyBuyers as $index => $buyer) {
            $at = $now->subDays(27)->setTime(9, 0)->addMinutes(intdiv(18 * 24 * 60 * $index, max(1, $earlyBuyers->count() - 1)));
            $this->paidSeat($context, $showcase, $earlyBird, $buyer, $at);
        }

        $emil = $context->persona(Persona::Emil);
        $this->clock($context, $now->subDays(27)->setTime(20, 15), function () use ($context, $earlyBird, $emil): void {
            $this->checkout->register($context, $earlyBird, $emil);
            $this->checkout->checkout($context, $emil, InvoiceRoute::KEY);
        });

        [$overdue, $lapsed] = $members->slice(8, 2)->values()->all() + [null, null];

        if ($overdue !== null) {
            // Ordered by transfer two weeks ago, never paid: past its due day.
            $this->pendingSeat($context, $earlyBird, $overdue, $now->subDays(15)->setTime(18, 40));
        }

        if ($lapsed !== null) {
            // Never paid either, and the orga cancelled it by hand.
            $order = $this->pendingSeat($context, $earlyBird, $lapsed, $now->subDays(20)->setTime(12, 5));
            $this->clock($context, $now->subDays(10)->setTime(10, 0), fn () => $context->as('commerce')->dispatch(CancelUnpaidOrder::class, $order->refresh()));
        }

        // The seat ticket, on sale for a week.
        $max = $seat->maxQuantityPerRegistration();
        $seatBuyers = collect([$context->persona(Persona::Anna), $context->persona(Persona::David)])
            ->concat($members->slice(10, 5))
            ->values();

        foreach ($seatBuyers as $index => $buyer) {
            $this->paidSeat($context, $showcase, $seat, $buyer, $this->presaleMoment($now, $index), quantity: $index < 2 ? 1 : self::seatsFor($index, $max));
        }

        // Emil's transfer, ordered five days ago: still within its seven days,
        // and older than his support request about it (Operations).
        $this->pendingSeat($context, $seat, $emil, $now->subDays(5)->setTime(18, 20));

        if ($members->has(15)) {
            $this->pendingSeat($context, $seat, $members[15], null);
        }

        $code = $this->helperCode();

        if ($members->has(16) && $code !== null) {
            $this->paidSeat($context, $showcase, $seat, $members[16], $this->presaleMoment($now, 3), coupon: $code);
        }

        if ($members->has(17)) {
            $this->atTheDoor($context, $seat, $members[17], null);
        }

        if ($members->has(18)) {
            // Paid twice for one order; the orga refunds it four days ago,
            // when the support desk answers the buyer's request (Operations).
            $order = $this->paidSeat($context, $showcase, $seat, $members[18], $this->presaleMoment($now, 1));
            $this->refund($context, $order, $now->subDays(4)->addMinutes(30), RefundReason::CustomerRequest, 'Doppelt gekauft, eine Bestellung erstattet.');
        }

        $rest = $members->slice(19)->values();
        $this->rows($context, $showcase, $rest->first(), TicketingNames::BEN_ROW_PRESALE, benFirst: true);
        $this->visits($context, $showcase, $rest->slice(1, 8)->values());
        $this->crew($context, $showcase, $rest->slice(9, 6)->values(), approve: 3, reject: 1);
        $this->sponsors($context, $showcase, $rest->slice(15, 2)->values());

        // The daily dunning sweep, for this brand only: Emil's Rechnung is
        // nearly two weeks past due (first reminder level).
        $context->as('commerce')->dispatch(RaiseDunningLevel::class, (string) $context->brand()->getKey());
    }

    /**
     * The Turniertag was on sale before it was called off: paid tournament
     * tickets and a few spectators. The refunds come after the
     * cancellation (`finish()`).
     */
    private function cancelled(ShowcaseEvent $showcase, ShowcaseContext $context): void
    {
        $ticket = $this->type($showcase, TicketingNames::TYPE_TOURNAMENT);
        $members = $context->members()->slice(100)->values();

        foreach ($members->take(12) as $buyer) {
            $this->paidSeat($context, $showcase, $ticket, $buyer, null);
        }

        $this->visits($context, $showcase, $members->slice(12, 8)->values());
    }

    /**
     * Two clans buy a row each, paid by transfer, and the orga moves Ben's
     * onto his row ("Reihe B1" / "Reihe C1") where the first fit gave him
     * another, so the floor slice finds it by name.
     *
     * The checkout offers the Clan-Bereich's rows first, "Reihe B1" before
     * the others (`FittingSeatRows`, `Saalplan`), so whoever buys first gets
     * it. At the Vorverkauf that is Ben (`$benFirst`): bought second, he
     * would sit in "Reihe B2" with the other clan on "Reihe B1", and the
     * move onto an occupied row is refused. At the live edition the other
     * clan buys first and Ben's row is moved to the empty "Reihe C1".
     */
    private function rows(ShowcaseContext $context, ShowcaseEvent $showcase, ?User $otherCaptain, string $bensRow, bool $benFirst = false): void
    {
        $row = RegistrationType::query()
            ->where('event_id', $showcase->event->getKey())
            ->where('name', TicketingNames::TYPE_ROW)
            ->first();

        if ($row === null) {
            return;
        }

        $first = $this->moment($showcase, 3, 10) ?? $context->clock()->startedAt()->subDays(5)->setTime(19, 30);
        $second = $this->moment($showcase, 6, 10) ?? $context->clock()->startedAt()->subDays(2)->setTime(21, 10);

        $ben = $context->persona(Persona::Ben);
        [$bensMoment, $othersMoment] = $benFirst ? [$first, $second] : [$second, $first];

        if ($benFirst) {
            $this->paidSeat($context, $showcase, $row, $ben, $bensMoment, withAddress: true);
        }

        if ($otherCaptain !== null) {
            $this->paidSeat($context, $showcase, $row, $otherCaptain, $othersMoment, withAddress: true);
        }

        if (! $benFirst) {
            $this->paidSeat($context, $showcase, $row, $ben, $bensMoment, withAddress: true);
        }

        $registration = Registration::query()
            ->where('registration_type_id', $row->getKey())
            ->where('registrant_user_id', $ben->getKey())
            ->sole();
        $claim = $this->prerequisites->rowClaim($registration);
        $target = $this->prerequisites->row($showcase->event, $bensRow);

        if ($claim === null || $target === null) {
            $context->note("Ticketing: Ben's row on {$showcase->event->slug} stays where the checkout put it, \"{$bensRow}\" is not on the plan.");

            return;
        }

        if ($claim->seat_row_id !== $target->getKey()) {
            $this->clock($context, $bensMoment->addHour(), fn () => $context->as('resources')->dispatch(MoveRowClaim::class, $claim, $target, MoveRowClaim::ACTOR_OPERATOR, null));
        }
    }

    /**
     * @param  Collection<int, User>  $visitors
     */
    private function visits(ShowcaseContext $context, ShowcaseEvent $showcase, Collection $visitors, bool $single = false): void
    {
        $visit = $this->type($showcase, TicketingNames::TYPE_VISIT);

        foreach ($visitors as $index => $visitor) {
            // Every fourth visitor brings someone, unless the places are counted one by one.
            $quantity = ! $single && $index % 4 === 1 ? 2 : 1;

            $this->clock($context, $this->moment($showcase, $index, max(1, $visitors->count())), fn () => $this->checkout->register($context, $visit, $visitor, quantity: $quantity));
        }
    }

    /**
     * Crew applications: the first ones approved a day after they came in,
     * one rejected, the rest left for the orga's queue. The decisions carry
     * the oldest member as the reviewer — the showcase has no orga persona
     * (the real orga logs in with its own accounts).
     *
     * @param  Collection<int, User>  $applicants
     */
    private function crew(ShowcaseContext $context, ShowcaseEvent $showcase, Collection $applicants, int $approve, int $reject): void
    {
        $crew = $this->type($showcase, TicketingNames::TYPE_CREW);
        $reviewer = (string) $context->members()->first()?->getKey();

        foreach ($applicants as $index => $applicant) {
            $at = $this->moment($showcase, $index, max(1, $applicants->count()));
            $registration = $this->clock($context, $at, fn (): Registration => $this->checkout->register($context, $crew, $applicant));
            $decidedAt = $at?->addDay();

            if ($index < $approve) {
                $this->clock($context, $decidedAt, fn () => $context->as('registration')->dispatch(ApproveRegistration::class, $registration->refresh(), $reviewer));
            } elseif ($index < $approve + $reject) {
                $this->clock($context, $decidedAt, fn () => $context->as('registration')->dispatch(RejectRegistration::class, $registration->refresh(), $reviewer, 'crew-full'));
            }
        }
    }

    /**
     * Two sponsors, each on a Rechnung payable in 30 days: Hexatech by its
     * personal invitation, paid, and with two booth crew added free of
     * charge (ADR-0036, a free amendment); Northwind Energy by the open
     * invitation, its invoice still open.
     *
     * @param  Collection<int, User>  $contacts
     */
    private function sponsors(ShowcaseContext $context, ShowcaseEvent $showcase, Collection $contacts): void
    {
        $sponsor = $this->type($showcase, TicketingNames::TYPE_SPONSOR);
        $tokens = InvitationToken::query()->where('registration_type_id', $sponsor->getKey())->get()->keyBy('label');
        [$hexatech, $northwind] = $contacts->all() + [null, null];

        if ($hexatech !== null && $tokens->has(TicketingNames::SPONSOR_PERSONAL_TOKEN_LABEL)) {
            $registration = $this->checkout->register($context, $sponsor, $hexatech, invitationToken: $tokens[TicketingNames::SPONSOR_PERSONAL_TOKEN_LABEL]->token, organizationName: 'Hexatech GmbH');
            $order = $this->checkout->orderFor($registration);

            if ($order !== null) {
                $this->checkout->book($context, $order, reference: 'Hexatech Sponsoring');
            }

            $context->as('registration')->dispatch(
                AmendRegistration::class,
                $registration->refresh(),
                [new GrantData(kind: GrantKind::Admission, role: 'sponsor', quantity: 2)],
                null,
                'Zwei Standbetreuer, im Paket enthalten.',
            );
        }

        if ($northwind !== null && $tokens->has(TicketingNames::SPONSOR_OPEN_TOKEN_LABEL)) {
            $this->checkout->register($context, $sponsor, $northwind, invitationToken: $tokens[TicketingNames::SPONSOR_OPEN_TOKEN_LABEL]->token, organizationName: 'Northwind Energy AG');
        }
    }

    /**
     * Registers, checks out by transfer, and books the transfer when it
     * arrives — {@see self::BOOKED_AFTER_DAYS} later for a dated order, at
     * once on the real clock.
     */
    private function paidSeat(
        ShowcaseContext $context,
        ShowcaseEvent $showcase,
        RegistrationType $type,
        User $buyer,
        ?CarbonImmutable $at,
        int $quantity = 1,
        ?string $coupon = null,
        bool $withAddress = false,
    ): Order {
        $order = $this->clock($context, $at, function () use ($context, $type, $buyer, $quantity, $coupon, $withAddress): Order {
            $this->checkout->register($context, $type, $buyer, quantity: $quantity);

            return $this->checkout->checkout($context, $buyer, SettlementProviders::BANK_TRANSFER, couponCode: $coupon, withAddress: $withAddress);
        });

        $bookedAt = $at === null ? null : $this->bookingMoment($showcase, $at);

        return $this->clock($context, $bookedAt, fn (): Order => $this->checkout->book($context, $order, reference: 'Überweisung '.SettlementInstructions::orderReference($order)));
    }

    /** Registers and checks out by transfer; the money has not arrived. */
    private function pendingSeat(ShowcaseContext $context, RegistrationType $type, User $buyer, ?CarbonImmutable $at): Order
    {
        return $this->clock($context, $at, function () use ($context, $type, $buyer): Order {
            $this->checkout->register($context, $type, $buyer);

            return $this->checkout->checkout($context, $buyer, SettlementProviders::BANK_TRANSFER);
        });
    }

    /** Registers and chooses to pay at the entrance; `Live` takes the money at the cash desk. */
    private function atTheDoor(ShowcaseContext $context, RegistrationType $type, User $buyer, ?CarbonImmutable $at): Order
    {
        return $this->clock($context, $at, function () use ($context, $type, $buyer): Order {
            $this->checkout->register($context, $type, $buyer);

            return $this->checkout->checkout($context, $buyer, SettlementProviders::ON_SITE);
        });
    }

    private function refund(ShowcaseContext $context, Order $order, ?CarbonImmutable $at, RefundReason $reason, string $note): void
    {
        $this->clock($context, $at, fn () => $context->as('commerce')->dispatch(RefundOrder::class, $order->refresh(), $reason->value, $note));
    }

    /**
     * When the transfer of an order placed at `$at` is booked: two days
     * later, but before the doors open for an order placed in the last
     * days, and never past the real now.
     */
    private function bookingMoment(ShowcaseEvent $showcase, CarbonImmutable $at): CarbonImmutable
    {
        $booked = $at->addDays(self::BOOKED_AFTER_DAYS);
        $limit = CarbonImmutable::now();

        if ($showcase->isPast() || $showcase->stage === ShowcaseStage::Live) {
            $limit = $limit->min($showcase->startsAt()->subHour());
        }

        return $booked->min($limit)->max($at);
    }

    /**
     * The moment of the `$index`-th of `$count` sales: the sales window of
     * a past event, the month before the live edition opened, or null (the
     * real now) for every other event.
     */
    private function moment(ShowcaseEvent $showcase, int $index, int $count): ?CarbonImmutable
    {
        if ($showcase->isPast()) {
            return $showcase->spread(ShowcasePhase::Sales, $index, $count);
        }

        if ($showcase->stage !== ShowcaseStage::Live) {
            return null;
        }

        $from = $showcase->startsAt()->subDays(30);
        $until = $showcase->startsAt()->subDays(2);
        $span = $until->getTimestamp() - $from->getTimestamp();
        $index = max(0, min($index, $count - 1));

        return $from->addSeconds(intdiv($span * $index, max(1, $count - 1)));
    }

    /** The presale's seat sales: spread over the week the ticket has been on sale. */
    private function presaleMoment(CarbonImmutable $now, int $index): CarbonImmutable
    {
        return $now->subDays(7)->setTime(10, 0)->addHours(11 * $index)->min($now->subHour());
    }

    /**
     * Members who had an account by `$moment`, oldest first, from the
     * `$skip`-th on.
     *
     * @return Collection<int, User>
     */
    private function membersJoinedBy(ShowcaseContext $context, CarbonImmutable $moment, int $skip): Collection
    {
        return $context->members()
            ->filter(fn (User $member): bool => $member->created_at !== null && $member->created_at->lessThanOrEqualTo($moment))
            ->slice($skip)
            ->values();
    }

    /** One of the "Helferdank" coupon's single-use codes, for the redemption. */
    private function helperCode(): ?string
    {
        $coupon = Coupon::query()->where('name', TicketingNames::COUPON_REDEEMED)->first();

        return $coupon === null ? null : CouponCode::query()->where('coupon_id', $coupon->getKey())->orderBy('id')->value('code');
    }

    private function type(ShowcaseEvent $showcase, string $name): RegistrationType
    {
        return RegistrationType::query()
            ->where('event_id', $showcase->event->getKey())
            ->where('name', $name)
            ->first()
            ?? throw new LogicException("The showcase event [{$showcase->event->slug}] has no registration type [{$name}].");
    }

    /**
     * @template TReturn
     *
     * @param  \Closure(): TReturn  $callback
     * @return TReturn
     */
    private function clock(ShowcaseContext $context, ?CarbonImmutable $at, \Closure $callback): mixed
    {
        return $at === null ? $context->clock()->real($callback) : $context->clock()->at($at, $callback);
    }
}
