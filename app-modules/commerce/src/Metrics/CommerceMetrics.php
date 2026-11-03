<?php

declare(strict_types=1);

namespace Konventix\Commerce\Metrics;

use Konventix\Platform\Observability\MetricDefinition;
use Konventix\Platform\Observability\MetricKind;

/**
 * Commerce's entries in the metric catalogue (ADR-0059). Counters are
 * incremented by the listeners in src/Listeners/Metrics and the webhook
 * middleware; gauges are answered by CommerceGauges at scrape time.
 */
final class CommerceMetrics
{
    public const array WEBHOOK_PROVIDERS = ['stripe', 'mollie', 'unzer'];

    public const string WEBHOOK_SEEDED_KEY = 'commerce:metrics:webhook-seeded-at';

    public static function webhookReceivedKey(string $provider): string
    {
        return 'commerce:metrics:webhook-received:'.$provider;
    }

    /** @return list<MetricDefinition> */
    public static function definitions(): array
    {
        return [
            new MetricDefinition('orders_total', MetricKind::Counter, 'Orders by outcome: placed, paid, cancelled, abandoned (an abandoned checkout, D-CHK-01).', ['brand', 'outcome']),
            new MetricDefinition('order_paid_amount_cents_total', MetricKind::Counter, 'Gross amount of paid orders, in cents, per brand and currency.', ['brand', 'currency']),
            new MetricDefinition('payments_total', MetricKind::Counter, 'Payment events by provider and outcome: received, failed, abandoned (an attempt that ran out or was replaced, D-CHK-02), reversed.', ['brand', 'provider', 'outcome']),
            new MetricDefinition('carts_expired_total', MetricKind::Counter, 'Carts the expiry sweep closed.', ['brand']),
            new MetricDefinition('stock_exhausted_total', MetricKind::Counter, 'Variants that ran out while someone was buying.', ['brand']),
            new MetricDefinition('waiting_room_admissions_total', MetricKind::Counter, 'Tickets admitted from the waiting room.', ['brand']),
            new MetricDefinition('waiting_room_tickets_refused_total', MetricKind::Counter, 'New waiting-room tickets refused, by the cap that refused them: client (one browser) or ip (the network ceiling).', ['brand', 'cap']),
            new MetricDefinition('payment_webhooks_total', MetricKind::Counter, 'PSP webhooks by provider and outcome: accepted (2xx), rejected (4xx), error (5xx), throttled (refused by the rate limit before any handler ran).', ['provider', 'outcome']),
            new MetricDefinition('stripe_webhook_rejected_total', MetricKind::Counter, 'Stripe webhook deliveries refused with 400, by reason: secret_missing, signature_mismatch, payload_invalid.', ['reason']),
            new MetricDefinition('payment_webhook_duration_seconds', MetricKind::Histogram, 'Time to answer a PSP webhook.', ['provider'], [0.05, 0.1, 0.25, 0.5, 1, 2.5, 5, 10]),
            new MetricDefinition('payments_awaiting_webhook', MetricKind::Gauge, 'Hosted payments past their session lifetime that the provider has not answered with any webhook since they started.', ['provider']),
            new MetricDefinition('payments_pending', MetricKind::Gauge, 'Orders still awaiting payment.', ['brand']),
            new MetricDefinition('deferred_orders_open', MetricKind::Gauge, 'Orders waiting for a bank transfer or a payment at the entrance (ADR-0071).', ['brand', 'provider']),
            new MetricDefinition('deferred_orders_overdue', MetricKind::Gauge, 'Bank transfer orders past their due day — shown, never enforced (ADR-0071).', ['brand', 'provider']),
            new MetricDefinition('waiting_room_depth', MetricKind::Gauge, 'Tickets queued in the waiting room.', ['brand']),
            new MetricDefinition('waiting_room_last_admission_timestamp_seconds', MetricKind::Gauge, 'When the admission tick last ran for the brand.', ['brand']),
            new MetricDefinition('payment_webhook_last_received_timestamp_seconds', MetricKind::Gauge, 'When a webhook from the provider last arrived; seeded with the first scrape after deploy.', ['provider']),
            new MetricDefinition('coupon_redemptions_total', MetricKind::Counter, 'Coupon uses by transition: spent (the order was paid) or released (a use came back).', ['brand', 'state']),
            new MetricDefinition('coupon_discount_gross_cents_total', MetricKind::Counter, 'Gross discount granted by spent coupon uses, in cents, per brand and currency.', ['brand', 'currency']),
            new MetricDefinition('fulfillment_refusals_total', MetricKind::Counter, 'Products refused at the cart or the checkout for a fulfillment reason (ADR-0087): mixed, other_event, no_ticket, no_pickup_point, no_event, not_available.', ['brand', 'reason']),
            new MetricDefinition('pickup_reminders_total', MetricKind::Counter, 'Day-before pickup reminders by outcome (D-COM-32): sent, refused (the guest has no address), failed (the mail threw; tried again on the next tick).', ['brand', 'outcome']),
            new MetricDefinition('pickup_lines_total', MetricKind::Counter, 'Goods lines of pickup orders moved on (D-COM-24): prepared, partial (some units handed over), handed_over (the last unit).', ['brand', 'outcome']),
        ];
    }
}
