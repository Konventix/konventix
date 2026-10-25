<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Ticketing;

use Carbon\CarbonImmutable;
use Database\Seeders\Demo\Showcase\Persona;
use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcaseStage;
use Illuminate\Support\Collection;
use Konventix\Commerce\Actions\HandOverLines;
use Konventix\Commerce\Actions\MarkLinePrepared;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentMethod;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Commerce\Settlement\SettlementProviders;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Identity\Models\User;
use Konventix\Registration\Actions\CancelRegistration;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Models\WaitlistEntry;

/**
 * The event days (the `Live` phase): the cash desk takes the money of the
 * orders that chose to pay at the entrance (`BookPayment` with cash or the
 * card terminal, the "Kasse", #360), and on the live edition a day-visitor
 * place goes to the waiting list's first in line and the drinks
 * pre-orders stand at the pickup point in every state.
 */
final class TicketingLive
{
    public function __construct(
        private readonly TicketingCheckout $checkout,
        private readonly TicketingPrerequisites $prerequisites,
    ) {}

    public function seed(ShowcaseEvent $showcase, ShowcaseContext $context): void
    {
        match ($showcase->stage) {
            ShowcaseStage::Archived, ShowcaseStage::Concluded => $this->cashDesk($showcase, $context, leaveWaiting: 0),
            ShowcaseStage::Live => $this->liveEdition($showcase, $context),
            default => null,
        };
    }

    private function liveEdition(ShowcaseEvent $showcase, ShowcaseContext $context): void
    {
        // One guest still outside: the cash desk shows an order waiting for them.
        $this->cashDesk($showcase, $context, leaveWaiting: 1);
        $this->offerPlaceToWaitlist($showcase, $context);
        $this->pickups($showcase, $context);
    }

    /**
     * The guests who chose to pay at the entrance pay at the cash desk on
     * the first day — the first by card, the rest in cash —, all but
     * `$leaveWaiting` of them. A past event's desk opens at its first
     * hour, the live edition's took yesterday's guests and takes one today.
     */
    private function cashDesk(ShowcaseEvent $showcase, ShowcaseContext $context, int $leaveWaiting): void
    {
        $orders = $this->ordersAtTheDoor($showcase);
        $toBook = $orders->slice(0, max(0, $orders->count() - $leaveWaiting))->values();

        foreach ($toBook as $index => $order) {
            $at = $showcase->stage === ShowcaseStage::Live && $index === $toBook->count() - 1
                ? null
                : $showcase->startsAt()->addMinutes(20 + 35 * $index);
            $method = $index === 0 ? PaymentMethod::CardTerminal : PaymentMethod::Cash;

            $this->clock($context, $at, fn (): Order => $this->checkout->book($context, $order, $method, $method === PaymentMethod::CardTerminal ? 'SumUp-Terminal Einlass' : 'Kasse Einlass'));
        }
    }

    /**
     * A day visitor cannot come after all and cancels on the first
     * evening; the released place is offered to the first person on the
     * waiting list (D-REG-12, `PromoteOnQuotaReleased`) — for 48 hours from
     * the real now, so the offer is open when somebody looks.
     *
     * The visitor is one who plays in no tournament of the event: the
     * competition slice's teams are entered by then (`Entries`), and a
     * cancelled ticket takes its holder off the roster, which would leave a
     * team of the live Rocket League field short of a player.
     */
    private function offerPlaceToWaitlist(ShowcaseEvent $showcase, ShowcaseContext $context): void
    {
        $visit = $this->type($showcase, TicketingNames::TYPE_VISIT);

        if ($visit === null || ! WaitlistEntry::query()->where('registration_type_id', $visit->getKey())->exists()) {
            return;
        }

        $players = CompetitionTeamMember::query()
            ->whereIn('competition_team_id', CompetitionTeam::query()->where('event_id', $showcase->event->getKey())->select('id'))
            ->pluck('user_id')
            ->all();

        $registration = Registration::query()
            ->where('registration_type_id', $visit->getKey())
            ->where('status', RegistrationStatus::Confirmed)
            ->whereNotIn('registrant_user_id', $players)
            ->orderByDesc('submitted_at')
            ->first();

        if ($registration === null) {
            return;
        }

        $context->clock()->real(fn () => $context->as('registration')->dispatch(
            CancelRegistration::class,
            $registration,
            (string) $registration->registrant_user_id,
            'plans-changed',
        ));
    }

    /**
     * The drinks pre-order (F5b–F5d): five orders of ticket holders, one at
     * each step — paid, prepared, partly handed over, done, and a 16+ one
     * waiting for the ID check. Bought by transfer three days before the
     * doors opened (D-COM-35: a pickup order's transfer is due by the day
     * before), booked the day after, prepared and handed over today.
     * Needs the floor slice's pickup station and the admission slice's
     * named holders; without them the orders are left out.
     */
    private function pickups(ShowcaseEvent $showcase, ShowcaseContext $context): void
    {
        if (! $this->prerequisites->hasPickupPoint($showcase->event)) {
            $context->note("Ticketing: pickup orders on {$showcase->event->slug} skipped, the floor slice's pickup station \"Abholung\" is missing.");

            return;
        }

        $holders = $this->ticketHolders($showcase, $context);

        if ($holders->isEmpty()) {
            $context->note("Ticketing: pickup orders on {$showcase->event->slug} skipped, nobody holds a ticket in their own name (admission slice).");

            return;
        }

        $variants = $this->pickupVariants($showcase);
        $steps = [
            ['Club-Mate|0,5 l', 6, 'paid', false],
            ['Club-Mate|0,5 l', 4, 'prepared', false],
            ['Club-Mate|Kasten 20 × 0,5 l', 2, 'partial', false],
            ['Cola|0,33 l', 3, 'done', false],
            ['Radler|Radler 0,5 l', 4, 'prepared', true],
        ];

        foreach ($steps as $index => [$label, $quantity, $step, $ageRestricted]) {
            $variant = $variants[$label] ?? null;

            if ($variant === null) {
                continue;
            }

            $buyer = $holders[$index % $holders->count()];
            $boughtAt = $showcase->startsAt()->subDays(3)->setTime(18, 0)->addMinutes(17 * $index);

            $order = $this->clock($context, $boughtAt, function () use ($context, $buyer, $variant, $quantity, $index, $variants): Order {
                $this->checkout->addToCart($context, $buyer, $variant, $quantity);

                // The first buyer takes a pretzel along.
                if ($index === 0 && isset($variants['Brezel|'])) {
                    $this->checkout->addToCart($context, $buyer, $variants['Brezel|'], 2);
                }

                return $this->checkout->checkout($context, $buyer, SettlementProviders::BANK_TRANSFER);
            });

            $order = $this->clock($context, $boughtAt->addDay(), fn (): Order => $this->checkout->book($context, $order, reference: 'Überweisung Getränke'));
            $goods = OrderLine::query()->where('order_id', $order->getKey())->where('settles_kind', 'product')->orderBy('position')->first();

            if ($goods === null) {
                continue;
            }

            $context->clock()->real(function () use ($context, $order, $goods, $quantity, $step, $ageRestricted): void {
                match ($step) {
                    'prepared' => $context->as('commerce')->dispatch(MarkLinePrepared::class, $goods),
                    'partial' => $context->as('commerce')->dispatch(HandOverLines::class, $order->refresh(), [(string) $goods->getKey() => 1], $ageRestricted),
                    'done' => $context->as('commerce')->dispatch(HandOverLines::class, $order->refresh(), [(string) $goods->getKey() => $quantity], $ageRestricted),
                    default => null,
                };
            });
        }
    }

    /**
     * Who holds a ticket of the live edition in their own name: Anna and
     * David first, then the members with a seat.
     *
     * @return Collection<int, User>
     */
    private function ticketHolders(ShowcaseEvent $showcase, ShowcaseContext $context): Collection
    {
        $candidates = collect([$context->persona(Persona::Anna), $context->persona(Persona::David)])
            ->concat($context->members()->slice(10, 30));

        return $candidates
            ->filter(fn (User $user): bool => $this->prerequisites->holdsTicket((string) $user->getKey(), $showcase->event))
            ->take(5)
            ->values();
    }

    /**
     * The live edition's pickup goods, keyed "product|variant" (a one-size
     * product's implicit variant has no label of its own).
     *
     * @return array<string, ProductVariant>
     */
    private function pickupVariants(ShowcaseEvent $showcase): array
    {
        $variants = [];

        foreach (Product::query()->where('event_id', $showcase->event->getKey())->with('variants.product')->get() as $product) {
            foreach ($product->variants as $variant) {
                $variants[$product->name.'|'.$variant->label] = $variant;
            }
        }

        return $variants;
    }

    /**
     * The event's orders still waiting for a payment at the entrance,
     * oldest first.
     *
     * @return Collection<int, Order>
     */
    private function ordersAtTheDoor(ShowcaseEvent $showcase): Collection
    {
        return Order::query()
            ->where('event_id', $showcase->event->getKey())
            ->where('status', OrderStatus::Pending)
            ->orderBy('created_at')
            ->get()
            ->filter(fn (Order $order): bool => $order->pendingPersonSettledPayment()?->provider === SettlementProviders::ON_SITE)
            ->values();
    }

    private function type(ShowcaseEvent $showcase, string $name): ?RegistrationType
    {
        return RegistrationType::query()
            ->where('event_id', $showcase->event->getKey())
            ->where('name', $name)
            ->first();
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
