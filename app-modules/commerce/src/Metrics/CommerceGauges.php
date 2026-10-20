<?php

declare(strict_types=1);

namespace Konventix\Commerce\Metrics;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\DeferredDueDay;
use Konventix\Commerce\Settlement\Stripe\StripeCredentials;
use Konventix\Commerce\WaitingRoom\WaitingRoomStore;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Observability\GaugeSnapshots;
use Laravel\Pennant\Feature;
use Spatie\Prometheus\Collectors\Collector;
use Spatie\Prometheus\Facades\Prometheus;

/**
 * Snapshot gauges (ADR-0059, 0.24.2 E22). The closures run in
 * `metrics:snapshot` (`GaugeSnapshots`), not at scrape time, outside any
 * brand context, so queries drop the brand scope and group by brand
 * themselves.
 *
 * **Every label set a gauge can carry is written on every scrape.** The
 * registry only ever *sets* the rows a closure returns — the Redis storage
 * (`config/prometheus.php`) keeps a series until something overwrites it,
 * and the in-memory one behaves the same within a process. A closure that
 * returns rows only for brands with something to report therefore leaves
 * the last non-zero value standing after the condition has passed: on dev,
 * `payments_pending{brand="sxlan"} 1` outlived the pending order by two
 * days and held KonventixWebhookSilence lit against an empty table
 * (2026-09-13). So `payments_pending` reports every brand, `0` included,
 * and the waiting-room gauges report every brand the feature is on for.
 * A brand that is deleted or has the feature switched off still leaves
 * its last row behind; that is the one case this does not cover, and it
 * is noted in TODO.md.
 *
 * The webhook timestamp is the one gauge with memory: the middleware writes
 * the last arrival per provider into the persistent store (0.24.0 spec §3 —
 * an LRU pass on the cache would reset it to the seed, which then ages into
 * a false KonventixWebhookSilence), and a provider that has not
 * been heard from since the deploy reports the moment of the first scrape
 * (`Cache::add`, set once, never overwritten). Without that seed a fresh
 * deploy with pending payments would trip KonventixWebhookSilence at once.
 *
 * Only a *configured* provider gets a row. `CommerceMetrics::WEBHOOK_PROVIDERS`
 * is the universe every alert and dashboard is written against, but on dev
 * (and on any instance that only takes one PSP) only Stripe exists — a row
 * for `mollie`/`unzer` would seed a timestamp for a provider that will never
 * send a webhook, and once any payment sits pending long enough that seeded
 * age alone trips KonventixWebhookSilence forever. Stripe is
 * instance-level, so "configured" is `StripeCredentials::configured()`
 * (ADR-0058); Mollie and Unzer are per-brand, so "configured" is "at least
 * one `SettlementAccount` row exists for that provider" — not whether it is
 * live or connected, since even a disconnected row means the provider was
 * wired up and could still receive a late webhook.
 */
final class CommerceGauges implements Collector
{
    /**
     * How long `payments_awaiting_webhook` keeps counting a payment after it
     * became overdue (#560): one checkout grace (`Cart::CHECKOUT_GRACE_MINUTES`)
     * plus one interval of the fifteen-minute `commerce:expire-carts` sweep.
     * By then a healthy instance has asked the provider and settled or called
     * off the order; a payment still pending past it is the sweep's case
     * (probe budget, unreachable provider, `unknown_payment_grace_hours`), not
     * a silent webhook, and must not hold KonventixWebhookSilence lit until
     * the provider next sends anything. Measured from the overdue age, so a
     * raised `webhook_overdue_minutes` moves the window instead of closing it.
     */
    public const int AWAITING_WEBHOOK_WINDOW_MINUTES = Cart::CHECKOUT_GRACE_MINUTES + 15;

    public function register(): void
    {
        $snapshots = app(GaugeSnapshots::class);
        $snapshots->define('commerce', fn (): array => $this->snapshot());

        Prometheus::addGauge('Payments pending')
            ->name('payments_pending')
            ->label('brand')
            ->helpText('Orders still awaiting payment.')
            ->value($snapshots->reader('commerce', 'payments_pending'));

        Prometheus::addGauge('Payments awaiting webhook')
            ->name('payments_awaiting_webhook')
            ->label('provider')
            ->helpText('Hosted payments past their session lifetime that the provider has not answered with any webhook since they started.')
            ->value($snapshots->reader('commerce', 'payments_awaiting_webhook'));

        Prometheus::addGauge('Deferred orders open')
            ->name('deferred_orders_open')
            ->labels(['brand', 'provider'])
            ->helpText('Orders waiting for a bank transfer or a payment at the entrance (ADR-0071).')
            ->value($snapshots->reader('commerce', 'deferred_orders_open'));

        Prometheus::addGauge('Deferred orders overdue')
            ->name('deferred_orders_overdue')
            ->labels(['brand', 'provider'])
            ->helpText('Bank transfer orders past their due day — shown, never enforced (ADR-0071).')
            ->value($snapshots->reader('commerce', 'deferred_orders_overdue'));

        Prometheus::addGauge('Waiting room depth')
            ->name('waiting_room_depth')
            ->label('brand')
            ->helpText('Tickets queued in the waiting room.')
            ->value($snapshots->reader('commerce', 'waiting_room_depth'));

        Prometheus::addGauge('Waiting room last admission')
            ->name('waiting_room_last_admission_timestamp_seconds')
            ->label('brand')
            ->helpText('When the admission tick last ran for the brand.')
            ->value($snapshots->reader('commerce', 'waiting_room_last_admission_timestamp_seconds'));

        Prometheus::addGauge('Webhook last received')
            ->name('payment_webhook_last_received_timestamp_seconds')
            ->label('provider')
            ->helpText('When a webhook from the provider last arrived; seeded with the first scrape after deploy.')
            ->value(function (): array {
                $store = Cache::store((string) config('cache.persistent_store'));
                $seededAt = $this->webhookSeededAt();

                $rows = [];

                foreach ($this->configuredWebhookProviders() as $provider) {
                    $rows[] = [(float) ($store->get(CommerceMetrics::webhookReceivedKey($provider)) ?? $seededAt), [$provider]];
                }

                return $rows;
            });
    }

    /**
     * Every snapshot-backed gauge's rows, computed by `metrics:snapshot`.
     *
     * @return array<string, list<array{0: float|int, 1: list<string>}>>
     */
    private function snapshot(): array
    {
        $deferred = $this->deferredOrderRows();

        return [
            'payments_pending' => $this->paymentsPending(),
            'payments_awaiting_webhook' => $this->paymentsAwaitingWebhook(),
            'deferred_orders_open' => $deferred['open'],
            'deferred_orders_overdue' => $deferred['overdue'],
            'waiting_room_depth' => $this->perWaitingRoomBrand(
                fn (WaitingRoomStore $store, Brand $brand): float => (float) $store->depth($brand->getKey()),
            ),
            'waiting_room_last_admission_timestamp_seconds' => $this->perWaitingRoomBrand(
                function (WaitingRoomStore $store, Brand $brand): ?float {
                    $timestamp = $store->lastAdmissionAt($brand->getKey())?->getTimestamp();

                    // Null until the first tick: a zero here would read as
                    // 1970 and trip KonventixWaitingRoomStuck on every
                    // brand that merely switched the feature on. The row
                    // stays absent, which is safe — absence cannot go stale.
                    return $timestamp === null ? null : (float) $timestamp;
                },
            ),
        ];
    }

    /**
     * @return list<array{0: float|int, 1: list<string>}>
     */
    private function paymentsPending(): array
    {
        $pending = Order::withoutBrandScope()
            ->where('status', OrderStatus::Pending)
            // ADR-0071 §7: money a person will book is not a webhook
            // that failed to arrive.
            ->notAwaitingDeferredSettlement()
            ->selectRaw('brand_id, count(*) as pending')
            ->groupBy('brand_id')
            ->pluck('pending', 'brand_id');

        // One row per brand, zero included: a row that is only
        // emitted while something is pending is never reset once
        // nothing is (class docblock).
        $rows = [];

        foreach (Brand::query()->pluck('slug', 'id') as $brandId => $slug) {
            $rows[] = [(int) ($pending[$brandId] ?? 0), [(string) $slug]];
        }

        return $rows;
    }

    /**
     * `payments_awaiting_webhook` (#535): per configured provider, the
     * pending payments on a still-pending order that opened a hosted session
     * (`external_id` set), are older than `commerce.metrics.webhook_overdue_minutes`
     * but not by more than `AWAITING_WEBHOOK_WINDOW_MINUTES` (#560),
     * and were created after the provider's last webhook arrival (or the
     * seed, when none was ever recorded). Their session has long expired and
     * the provider has said nothing at all since: broken delivery, not an
     * abandoned checkout. One grouped query; the per-provider cut-off is
     * applied in PHP because it lives in the persistent store.
     *
     * @return list<array{0: float|int, 1: list<string>}>
     */
    private function paymentsAwaitingWebhook(): array
    {
        $minutes = (int) config('commerce.metrics.webhook_overdue_minutes', 45);
        $overdueMinutes = $minutes > 0 ? $minutes : 45;
        $overdueBefore = now()->subMinutes($overdueMinutes);
        $countedSince = now()->subMinutes($overdueMinutes + self::AWAITING_WEBHOOK_WINDOW_MINUTES);

        $store = Cache::store((string) config('cache.persistent_store'));
        $seededAt = $this->webhookSeededAt();
        $providers = $this->configuredWebhookProviders();

        $payments = Payment::withoutBrandScope()
            ->toBase()
            ->join('orders', 'orders.id', '=', 'payments.order_id')
            ->where('payments.status', PaymentStatus::Pending->value)
            ->where('orders.status', OrderStatus::Pending->value)
            ->whereIn('payments.provider', $providers)
            ->whereNotNull('payments.external_id')
            ->where('payments.external_id', '!=', '')
            ->where('payments.created_at', '<', $overdueBefore)
            ->where('payments.created_at', '>=', $countedSince)
            ->select('payments.provider', 'payments.created_at')
            ->get();

        $rows = [];

        foreach ($providers as $provider) {
            $lastWebhook = Carbon::createFromTimestamp((int) ($store->get(CommerceMetrics::webhookReceivedKey($provider)) ?? $seededAt));

            $count = $payments
                ->where('provider', $provider)
                ->filter(fn (object $payment): bool => Carbon::parse($payment->created_at)->greaterThan($lastWebhook))
                ->count();

            $rows[] = [$count, [$provider]];
        }

        return $rows;
    }

    /**
     * The moment of the first look after deploy, set once and never
     * overwritten: what "last webhook" means for a provider that has not
     * been heard from yet.
     */
    private function webhookSeededAt(): int
    {
        $store = Cache::store((string) config('cache.persistent_store'));
        $store->add(CommerceMetrics::WEBHOOK_SEEDED_KEY, now()->getTimestamp());

        return (int) $store->get(CommerceMetrics::WEBHOOK_SEEDED_KEY);
    }

    /**
     * One query for both deferred gauges: grouped by brand, provider and
     * due day, with open and overdue derived from it. One row per brand and
     * deferred provider, zero included (class docblock): orders still owed
     * (`pending` or `payment_reversed`) whose pending payment waits on that
     * provider. Overdue is a transfer whose `settlement_due_on` has fully
     * passed in the brand's own calendar (the zone `PaymentWindow::endsFor()`
     * ends the day in) — the due day itself is not yet overdue.
     *
     * The rule is `DeferredDueDay::hasPassed()`, shared with `PaymentWindow`.
     *
     * @return array{open: list<array{float, list<string>}>, overdue: list<array{float, list<string>}>}
     */
    private function deferredOrderRows(): array
    {
        $grouped = Payment::withoutBrandScope()
            ->toBase()
            ->join('orders', 'orders.id', '=', 'payments.order_id')
            ->where('payments.status', PaymentStatus::Pending->value)
            ->whereIn('payments.provider', SettlementAccount::DEFERRED_PROVIDERS)
            ->whereIn('orders.status', [OrderStatus::Pending->value, OrderStatus::PaymentReversed->value])
            ->selectRaw('payments.brand_id as brand_id, payments.provider as provider, orders.settlement_due_on as due_on, count(distinct orders.id) as total')
            ->groupBy('payments.brand_id', 'payments.provider', 'orders.settlement_due_on')
            ->get();

        $dueDay = app(DeferredDueDay::class);
        $open = [];
        $overdue = [];

        foreach ($grouped as $row) {
            $key = $row->brand_id.'|'.$row->provider;
            $open[$key] = ($open[$key] ?? 0) + (int) $row->total;

            if ($row->due_on !== null && $dueDay->hasPassed((string) $row->brand_id, (string) $row->due_on)) {
                $overdue[$key] = ($overdue[$key] ?? 0) + (int) $row->total;
            }
        }

        $rows = ['open' => [], 'overdue' => []];

        foreach (Brand::query()->pluck('slug', 'id') as $brandId => $slug) {
            foreach (SettlementAccount::DEFERRED_PROVIDERS as $provider) {
                $rows['open'][] = [(float) ($open[$brandId.'|'.$provider] ?? 0), [(string) $slug, $provider]];
                $rows['overdue'][] = [(float) ($overdue[$brandId.'|'.$provider] ?? 0), [(string) $slug, $provider]];
            }
        }

        return $rows;
    }

    /**
     * The subset of `CommerceMetrics::WEBHOOK_PROVIDERS` this instance
     * actually has wired up, so a provider nobody configured never gets a
     * silence alert.
     *
     * @return list<string>
     */
    private function configuredWebhookProviders(): array
    {
        $configuredAccountProviders = SettlementAccount::withoutBrandScope()
            ->whereIn('provider', CommerceMetrics::WEBHOOK_PROVIDERS)
            ->distinct()
            ->pluck('provider')
            ->all();

        return array_values(array_filter(
            CommerceMetrics::WEBHOOK_PROVIDERS,
            fn (string $provider): bool => $provider === 'stripe'
                ? app(StripeCredentials::class)->configured()
                : in_array($provider, $configuredAccountProviders, true),
        ));
    }

    /**
     * @param  callable(WaitingRoomStore, Brand): ?float  $value
     * @return list<array{float, list<string>}>
     */
    private function perWaitingRoomBrand(callable $value): array
    {
        $store = app(WaitingRoomStore::class);
        $rows = [];

        foreach (Brand::query()->get() as $brand) {
            if (! Feature::for($brand)->active('commerce:waiting-room')) {
                continue;
            }

            $v = $value($store, $brand);

            if ($v !== null) {
                $rows[] = [$v, [(string) $brand->slug]];
            }
        }

        return $rows;
    }
}
