<?php

declare(strict_types=1);

namespace Konventix\Commerce\Metrics;

use Illuminate\Support\Facades\Cache;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\DeferredDueDay;
use Konventix\Commerce\Settlement\Stripe\StripeCredentials;
use Konventix\Commerce\WaitingRoom\WaitingRoomStore;
use Konventix\Platform\Models\Brand;
use Laravel\Pennant\Feature;
use Spatie\Prometheus\Collectors\Collector;
use Spatie\Prometheus\Facades\Prometheus;

/**
 * Scrape-time gauges (ADR-0059). Each closure runs when /metrics is
 * rendered, outside any brand context, so queries drop the brand scope and
 * group by brand themselves.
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
    public function register(): void
    {
        Prometheus::addGauge('Payments pending')
            ->name('payments_pending')
            ->label('brand')
            ->helpText('Orders still awaiting payment.')
            ->value(function (): array {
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
                return Brand::query()
                    ->pluck('slug', 'id')
                    ->map(fn (string $slug, string $brandId): array => [(int) ($pending[$brandId] ?? 0), [$slug]])
                    ->values()
                    ->all();
            });

        Prometheus::addGauge('Deferred orders open')
            ->name('deferred_orders_open')
            ->labels(['brand', 'provider'])
            ->helpText('Orders waiting for a bank transfer or a payment at the entrance (ADR-0071).')
            ->value(fn (): array => $this->deferredOrderRows(overdueOnly: false));

        Prometheus::addGauge('Deferred orders overdue')
            ->name('deferred_orders_overdue')
            ->labels(['brand', 'provider'])
            ->helpText('Bank transfer orders past their due day — shown, never enforced (ADR-0071).')
            ->value(fn (): array => $this->deferredOrderRows(overdueOnly: true));

        Prometheus::addGauge('Waiting room depth')
            ->name('waiting_room_depth')
            ->label('brand')
            ->helpText('Tickets queued in the waiting room.')
            ->value(fn (): array => $this->perWaitingRoomBrand(
                fn (WaitingRoomStore $store, Brand $brand): float => (float) $store->depth($brand->getKey()),
            ));

        Prometheus::addGauge('Waiting room last admission')
            ->name('waiting_room_last_admission_timestamp_seconds')
            ->label('brand')
            ->helpText('When the admission tick last ran for the brand.')
            ->value(fn (): array => $this->perWaitingRoomBrand(
                function (WaitingRoomStore $store, Brand $brand): ?float {
                    $timestamp = $store->lastAdmissionAt($brand->getKey())?->getTimestamp();

                    // Null until the first tick: a zero here would read as
                    // 1970 and trip KonventixWaitingRoomStuck on every
                    // brand that merely switched the feature on. The row
                    // stays absent, which is safe — absence cannot go stale.
                    return $timestamp === null ? null : (float) $timestamp;
                },
            ));

        Prometheus::addGauge('Webhook last received')
            ->name('payment_webhook_last_received_timestamp_seconds')
            ->label('provider')
            ->helpText('When a webhook from the provider last arrived; seeded with the first scrape after deploy.')
            ->value(function (): array {
                $store = Cache::store((string) config('cache.persistent_store'));
                $store->add(CommerceMetrics::WEBHOOK_SEEDED_KEY, now()->getTimestamp());
                $seededAt = (int) $store->get(CommerceMetrics::WEBHOOK_SEEDED_KEY);

                $rows = [];

                foreach ($this->configuredWebhookProviders() as $provider) {
                    $rows[] = [(float) ($store->get(CommerceMetrics::webhookReceivedKey($provider)) ?? $seededAt), [$provider]];
                }

                return $rows;
            });
    }

    /**
     * One row per brand and deferred provider, zero included (class
     * docblock): orders still owed (`pending` or `payment_reversed`) whose
     * pending payment waits on that provider. Overdue is a transfer whose
     * `settlement_due_on` has fully passed in the brand's own calendar
     * (the zone `PaymentWindow::endsFor()` ends the day in) — the due day itself is not yet overdue, and neither is the
     * next UTC day while it is still the due day at the brand.
     *
     * The rule is `DeferredDueDay::hasPassed()`, shared with `PaymentWindow`.
     *
     * @return list<array{float, list<string>}>
     */
    private function deferredOrderRows(bool $overdueOnly): array
    {
        $query = Payment::withoutBrandScope()
            ->toBase()
            ->join('orders', 'orders.id', '=', 'payments.order_id')
            ->where('payments.status', PaymentStatus::Pending->value)
            ->whereIn('payments.provider', SettlementAccount::DEFERRED_PROVIDERS)
            ->whereIn('orders.status', [OrderStatus::Pending->value, OrderStatus::PaymentReversed->value]);

        if ($overdueOnly) {
            // Grouped by due day as well, so "today" can be each brand's own.
            $query->whereNotNull('orders.settlement_due_on')
                ->groupBy('orders.settlement_due_on')
                ->addSelect('orders.settlement_due_on as due_on');
        }

        $brands = Brand::query()->pluck('slug', 'id');
        $dueDay = app(DeferredDueDay::class);
        $counts = [];

        foreach ($query
            ->selectRaw('payments.brand_id as brand_id, payments.provider as provider, count(distinct orders.id) as total')
            ->groupBy('payments.brand_id', 'payments.provider')
            ->get() as $row) {
            $brandId = (string) $row->brand_id;

            if ($overdueOnly) {
                if (! $dueDay->hasPassed($brandId, (string) $row->due_on)) {
                    continue;
                }
            }

            $key = $brandId.'|'.$row->provider;
            $counts[$key] = ($counts[$key] ?? 0) + (int) $row->total;
        }

        $rows = [];

        foreach ($brands as $brandId => $slug) {
            foreach (SettlementAccount::DEFERRED_PROVIDERS as $provider) {
                $rows[] = [(float) ($counts[$brandId.'|'.$provider] ?? 0), [(string) $slug, $provider]];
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
