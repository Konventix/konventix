<?php

declare(strict_types=1);

namespace Konventix\Platform\Analytics;

use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Cache;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Data\AnalyticsGoalData;
use Konventix\Platform\Data\AnalyticsRevenueData;
use Throwable;

/**
 * The funnel goals (#90, D-ANA-02, ADR-0101), decided on the server and
 * handed to the page as data, so the frozen checkout pages need no change
 * and a goal cannot fire twice by a reload.
 *
 * Two kinds:
 *  - route goals: rendering a page IS the goal (`ROUTE_GOALS`), computed with
 *    the page's masked path and sent with it;
 *  - one-time events (`flash`): an act the server saw succeed (a seat saved,
 *    an order paid) is put in the session and taken out by the next page
 *    render, which hands it to the browser exactly once.
 *
 * Properties carry public facts only. Never an id, a name, an email or a
 * reference; revenue is an amount and a currency.
 *
 * "Event page" is not here: it is a pageview goal in Plausible on the path
 * pattern `/events/*` (the masked path of `event.show`).
 */
final class AnalyticsGoals
{
    public const TICKET_SELECTION_STARTED = 'Ticket selection started';

    public const SEAT_CHOSEN = 'Seat chosen';

    public const CHECKOUT_STARTED = 'Checkout started';

    public const PURCHASE_COMPLETED = 'Purchase completed';

    /**
     * Route name => the goal that rendering it counts as.
     *
     *  - the registration form of a ticket type is where a ticket is chosen;
     *  - the second checkout step (documents and the order button) is where
     *    checkout has begun, for a cart, a registration and an order's
     *    pay-link alike. It is a page that renders, not a click, because the
     *    click on a hosted payment leaves the site before any script could
     *    report it.
     *
     * @var array<string, string>
     */
    public const ROUTE_GOALS = [
        'registration.show' => self::TICKET_SELECTION_STARTED,
        'commerce.cart.confirm' => self::CHECKOUT_STARTED,
        'commerce.pay.confirm' => self::CHECKOUT_STARTED,
        'commerce.pay.order.confirm' => self::CHECKOUT_STARTED,
    ];

    private const EVENTS_KEY = 'analytics.events';

    private const CHECKOUT_KEY = 'analytics.checkout_at';

    /** How long a checkout that began in this session may still end in a counted purchase. */
    private const CHECKOUT_WINDOW_SECONDS = 7200;

    public function __construct(
        private readonly AnalyticsSettings $settings,
        private readonly BrandContext $brand,
        private readonly Session $session,
    ) {}

    /**
     * The goal a route counts as, noting that this session began a checkout.
     *
     * @return list<AnalyticsGoalData>
     */
    public function forRoute(?string $routeName): array
    {
        $goal = self::ROUTE_GOALS[$routeName ?? ''] ?? null;

        if ($goal === null) {
            return [];
        }

        if ($goal === self::CHECKOUT_STARTED) {
            $this->session->put(self::CHECKOUT_KEY, time());
        }

        return [new AnalyticsGoalData($goal)];
    }

    /**
     * Queues a one-time goal for the visitor's next page. Silent when
     * analytics is off for this brand, and never throws: a goal is not worth
     * a failed request.
     *
     * @param  array<string, string>  $props
     * @param  array{amount: string, currency: string}|null  $revenue
     */
    public function flash(string $name, array $props = [], ?array $revenue = null): void
    {
        if ($this->settings->scriptIdFor($this->brand->current()) === null) {
            return;
        }

        try {
            $this->session->push(self::EVENTS_KEY, array_filter([
                'name' => $name,
                'props' => $props === [] ? null : $props,
                'revenue' => $revenue,
            ]));
        } catch (Throwable) {
            // Analytics never breaks a page.
        }
    }

    /**
     * The goals queued for this visitor, taken out of the session: each
     * leaves exactly once.
     *
     * @return list<AnalyticsGoalData>
     */
    public function pull(): array
    {
        $events = $this->session->pull(self::EVENTS_KEY, []);
        $goals = [];

        foreach (is_array($events) ? $events : [] as $event) {
            if (is_array($event) && is_string($event['name'] ?? null)) {
                $revenue = $event['revenue'] ?? null;

                $goals[] = new AnalyticsGoalData(
                    $event['name'],
                    is_array($event['props'] ?? null) ? $event['props'] : null,
                    is_array($revenue) ? new AnalyticsRevenueData((string) $revenue['amount'], (string) $revenue['currency']) : null,
                );
            }
        }

        return $goals;
    }

    /**
     * The order turned paid in this visitor's flow: they began a checkout in
     * this session, and the order was paid after that. Counted once per
     * order, whoever looks at it again, from a reload or from the mail link.
     * An order a webhook settles after the visitor has left is not counted
     * (nobody is there to report it); neither is one the buyer opens days
     * later.
     */
    public function purchaseCompleted(string $orderId, int $paidAt, string $amount, string $currency): void
    {
        try {
            $startedAt = $this->session->get(self::CHECKOUT_KEY);

            if (! is_int($startedAt) || time() - $startedAt > self::CHECKOUT_WINDOW_SECONDS || $paidAt < $startedAt - 5) {
                return;
            }

            if (! Cache::add('analytics:purchase:'.$orderId, 1, now()->addDays(90))) {
                return;
            }

            $this->session->forget(self::CHECKOUT_KEY);
            $this->flash(self::PURCHASE_COMPLETED, revenue: is_numeric($amount) && (float) $amount > 0
                ? ['amount' => $amount, 'currency' => $currency]
                : null);
        } catch (Throwable) {
            // Analytics never breaks a page.
        }
    }
}
