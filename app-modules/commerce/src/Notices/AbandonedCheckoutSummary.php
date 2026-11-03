<?php

declare(strict_types=1);

namespace Konventix\Commerce\Notices;

use Carbon\CarbonImmutable;
use Konventix\Commerce\Data\AbandonedCheckoutBuyerData;
use Konventix\Commerce\Data\AbandonedCheckoutSummaryData;
use Konventix\Commerce\Documents\DocumentNumberFormat;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Operations\AdminUrl;
use Konventix\Messaging\Contracts\NoticeSummary;
use Konventix\Messaging\Notices\NoticeSummaryEntry;
use Konventix\Messaging\Notices\NoticeSummaryInput;
use Konventix\Platform\Locales\Locales;
use Konventix\Platform\Users\UserDirectory;

/**
 * The 08:00 summary of abandoned checkouts (D-NTF-08, ADR-0095 point 7, #649
 * AP5): Commerce's builder for `commerce.checkout-abandoned`, whose default
 * delivery is the daily summary. Messaging hands it one brand's entries since
 * the last summary — one per order that ended abandoned
 * (`RaiseCheckoutAbandonedNoticeOnOrderCancelled`) — and sends what it builds
 * to stage 1 of the type's chain (D-NTF-07). An abandon is no news on its own
 * (D-CHK-02); what an orga may want to act on is the pattern:
 *
 * - **how many and how much** — the count and the orders' gross, one amount
 *   per currency. Built once for every recipient, so the amounts come
 *   formatted for each language the template speaks (`totalDe`, `totalEn`,
 *   the `reasonDe`/`reasonEn` precedent of `commerce.payment-reversed`): the
 *   payload never decides the reader's language, `SendMessage` does
 *   (the account's own, else the brand's, ADR-0068 §5);
 * - **who keeps trying** — a buyer with at least `REPEATED_CHECKOUTS`
 *   abandoned checkouts or at least `REPEATED_ATTEMPTS` payment attempts in
 *   the window, *and no purchase since*: a paid order of theirs on the brand
 *   whose payment came in after the first of those checkouts was started.
 *   "Since the start", not "since the abandon": the sweep calls a checkout
 *   off an hour after its last attempt, so a buyer who gave up on one order
 *   and paid a fresh one two minutes later (production's 9R1RC1KP) has bought
 *   *before* the abandon is recorded, and is no one to worry about. Named the
 *   way the order console names a payer (`UserDirectory`, else the billing
 *   party, else the template's own "unknown buyer"), never stored on the
 *   notice;
 * - **where to look** — the order console's "abandoned checkouts" view
 *   (D-CHK-05).
 *
 * Read from Commerce's own orders and payments, which a purge removes only
 * after thirty days (D-CHK-06); an order already gone still counts from the
 * payload it was raised with. Never null for entries: Messaging calls it only
 * with entries, and a day with abandons is worth the one mail.
 */
final class AbandonedCheckoutSummary implements NoticeSummary
{
    public const string TEMPLATE = 'commerce.checkout-abandoned-summary';

    /** D-NTF-08: abandoned checkouts in the window that make a buyer "repeated". */
    public const int REPEATED_CHECKOUTS = 2;

    /** D-NTF-08: payment attempts across those checkouts that make a buyer "repeated". */
    public const int REPEATED_ATTEMPTS = 3;

    public function __construct(
        private readonly AdminUrl $adminUrl,
        private readonly UserDirectory $users,
        private readonly Locales $locales,
    ) {}

    public function templateKey(): string
    {
        return self::TEMPLATE;
    }

    public function payload(NoticeSummaryInput $input): ?AbandonedCheckoutSummaryData
    {
        if ($input->entries === [] || $input->brandId === null) {
            return null;
        }

        $brandId = $input->brandId;
        $checkouts = $this->checkouts($input->entries);

        $totals = [];

        foreach ($checkouts as $checkout) {
            $totals[$checkout['currency']] = bcadd($totals[$checkout['currency']] ?? '0', $checkout['amount'], 2);
        }

        ksort($totals);

        return new AbandonedCheckoutSummaryData(
            count: count($checkouts),
            totalDe: $this->formatted($totals, 'de'),
            totalEn: $this->formatted($totals, 'en'),
            repeatedBuyers: $this->repeatedBuyers($brandId, $checkouts),
            url: $this->adminUrl->to($brandId, 'admin.orders.index', ['view' => 'abandoned']),
        );
    }

    /**
     * The totals as one recipient language writes them (`238,00 €` /
     * `€238.00`), joined with ` + ` when there is more than one currency.
     *
     * @param  array<string, numeric-string>  $totals
     */
    private function formatted(array $totals, string $locale): string
    {
        return $this->locales->within($locale, fn (): string => implode(' + ', array_map(
            fn (string $currency, string $amount): string => DocumentNumberFormat::money($amount, $currency),
            array_keys($totals),
            array_values($totals),
        )));
    }

    /**
     * One row per abandoned order: the order as it is now, else the payload
     * it was raised with.
     *
     * @param  list<NoticeSummaryEntry>  $entries
     * @return list<array{orderId: string, payerUserId: string|null, billingName: string|null, amount: numeric-string, currency: string, attempts: int, startedAt: CarbonImmutable}>
     */
    private function checkouts(array $entries): array
    {
        $orderIds = array_values(array_unique(array_map(fn (NoticeSummaryEntry $entry): string => $entry->subjectId, $entries)));

        $orders = Order::withoutBrandScope()->whereKey($orderIds)->get()->keyBy('id');

        $attempts = Payment::withoutBrandScope()
            ->whereIn('order_id', $orderIds)
            ->selectRaw('order_id, count(*) as attempts')
            ->groupBy('order_id')
            ->pluck('attempts', 'order_id');

        $rows = [];

        foreach ($entries as $entry) {
            if (isset($rows[$entry->subjectId])) {
                continue;
            }

            /** @var Order|null $order */
            $order = $orders->get($entry->subjectId);
            $payload = $entry->payload;

            $rows[$entry->subjectId] = $order === null
                ? [
                    'orderId' => $entry->subjectId,
                    'payerUserId' => is_string($payload['payerUserId'] ?? null) ? $payload['payerUserId'] : null,
                    'billingName' => null,
                    'amount' => is_numeric($payload['amount'] ?? null) ? (string) $payload['amount'] : '0.00',
                    'currency' => is_string($payload['currency'] ?? null) ? $payload['currency'] : 'EUR',
                    'attempts' => is_int($payload['attempts'] ?? null) ? $payload['attempts'] : 0,
                    'startedAt' => is_string($payload['startedAt'] ?? null) ? CarbonImmutable::parse($payload['startedAt']) : $entry->raisedAt,
                ]
                : [
                    'orderId' => $order->id,
                    'payerUserId' => $order->payer_user_id,
                    'billingName' => $order->billing_party?->displayName(),
                    'amount' => (string) $order->total_gross,
                    'currency' => $order->currency,
                    'attempts' => (int) ($attempts[$order->id] ?? 0),
                    'startedAt' => CarbonImmutable::instance($order->created_at ?? $entry->raisedAt),
                ];
        }

        return array_values($rows);
    }

    /**
     * @param  list<array{orderId: string, payerUserId: string|null, billingName: string|null, amount: numeric-string, currency: string, attempts: int, startedAt: CarbonImmutable}>  $checkouts
     * @return list<AbandonedCheckoutBuyerData>
     */
    private function repeatedBuyers(string $brandId, array $checkouts): array
    {
        /** @var array<string, array{checkouts: int, attempts: int, firstStart: CarbonImmutable, billingName: string|null}> $byBuyer */
        $byBuyer = [];

        foreach ($checkouts as $checkout) {
            if ($checkout['payerUserId'] === null) {
                continue;
            }

            $buyer = $byBuyer[$checkout['payerUserId']] ?? null;

            $byBuyer[$checkout['payerUserId']] = [
                'checkouts' => ($buyer['checkouts'] ?? 0) + 1,
                'attempts' => ($buyer['attempts'] ?? 0) + $checkout['attempts'],
                'firstStart' => $buyer === null || $checkout['startedAt']->lessThan($buyer['firstStart']) ? $checkout['startedAt'] : $buyer['firstStart'],
                'billingName' => $buyer['billingName'] ?? $checkout['billingName'],
            ];
        }

        $repeated = array_filter(
            $byBuyer,
            fn (array $buyer, string $payerUserId): bool => ($buyer['checkouts'] >= self::REPEATED_CHECKOUTS || $buyer['attempts'] >= self::REPEATED_ATTEMPTS)
                && ! $this->boughtSince($brandId, $payerUserId, $buyer['firstStart']),
            ARRAY_FILTER_USE_BOTH,
        );

        if ($repeated === []) {
            return [];
        }

        $names = $this->users->namesFor(array_keys($repeated), [$brandId]);

        $buyers = [];

        foreach ($repeated as $payerUserId => $figures) {
            $buyers[] = new AbandonedCheckoutBuyerData(
                name: $names[$payerUserId]['name'] ?? $figures['billingName'],
                checkouts: $figures['checkouts'],
                attempts: $figures['attempts'],
            );
        }

        usort($buyers, fn (AbandonedCheckoutBuyerData $a, AbandonedCheckoutBuyerData $b): int => [$b->checkouts, $b->attempts, $a->name] <=> [$a->checkouts, $a->attempts, $b->name]);

        return $buyers;
    }

    /**
     * A paid order of the buyer on the brand whose money came in at or after
     * `$since`. `paid_at` stays on a later refund or reversal: the buyer still
     * bought.
     */
    private function boughtSince(string $brandId, string $payerUserId, CarbonImmutable $since): bool
    {
        return Order::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('payer_user_id', $payerUserId)
            ->whereNotNull('paid_at')
            ->where('paid_at', '>=', $since)
            ->exists();
    }
}
