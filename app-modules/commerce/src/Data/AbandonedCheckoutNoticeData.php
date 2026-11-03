<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Enums\OperationsNoticeKind;
use Spatie\LaravelData\Data;

/**
 * The payload of one `commerce.checkout-abandoned` notice (D-NTF-08, #649
 * AP5): an order that ended as an abandoned checkout. Shaped like
 * `OperationsNoticeData` (`kind`/`title`/`detail`/`url`), so an operator who
 * switches the type from its daily summary to a chain or to in-app only gets
 * a readable `commerce.operations-notice`; the rest is what
 * `Notices\AbandonedCheckoutSummary` falls back on when the order itself has
 * been purged in the meantime (D-CHK-06).
 *
 * No name and no address: the summary looks the buyer up when it is built,
 * so a merged or deleted account is never named from a stale copy.
 *
 * - `attempts` — the order's payment attempts (hosted sessions) when it was
 *   abandoned; all of them were over by then.
 * - `startedAt` — when the order was placed (ISO-8601): a purchase after it
 *   is a purchase "since" this checkout.
 */
final class AbandonedCheckoutNoticeData extends Data
{
    public function __construct(
        public readonly OperationsNoticeKind $kind,
        public readonly string $title,
        public readonly string $detail,
        public readonly string $url,
        public readonly string $orderId,
        public readonly ?string $payerUserId,
        public readonly string $amount,
        public readonly string $currency,
        public readonly int $attempts,
        public readonly string $startedAt,
    ) {}
}
