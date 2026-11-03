<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners\Metrics;

use Konventix\Commerce\Events\PaymentAttemptAbandoned;
use Konventix\Commerce\Events\PaymentFailed;
use Konventix\Commerce\Events\PaymentReceived;
use Konventix\Commerce\Events\PaymentReversalRecorded;
use Konventix\Platform\Brands\BrandSlugs;
use Konventix\Platform\Observability\Metrics;

/**
 * Payment attempts by provider and outcome (ADR-0059). An abandoned attempt
 * (D-CHK-02) is its own outcome, `abandoned`, beside `failed`: since
 * 0.37.0 it no longer raises `PaymentFailed`, and counting it there would
 * keep the failure rate exactly as noisy as the mails were.
 */
final class RecordPaymentMetrics
{
    public function handle(PaymentReceived|PaymentFailed|PaymentAttemptAbandoned|PaymentReversalRecorded $event): void
    {
        [$provider, $outcome] = match ($event::class) {
            PaymentReceived::class => [$event->settlementMethod, 'received'],
            PaymentFailed::class => [$event->settlementMethod, 'failed'],
            PaymentAttemptAbandoned::class => [$event->provider, 'abandoned'],
            PaymentReversalRecorded::class => [$event->provider, 'reversed'],
        };

        app(Metrics::class)->increment('payments_total', [
            'brand' => BrandSlugs::of($event->brandId),
            'provider' => $provider,
            'outcome' => $outcome,
        ]);
    }
}
