<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers\Api;

use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Konventix\Commerce\Actions\RecordPaymentFailure;
use Konventix\Commerce\Actions\RecordPaymentReversal;
use Konventix\Commerce\Actions\RecordPaymentSuccess;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Enums\ReversalKind;
use Konventix\Commerce\Enums\ReversalStatus;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Queries\WebhookOrdersQuery;
use Konventix\Commerce\Queries\WebhookPaymentsQuery;
use Konventix\Commerce\Queries\WebhookSettlementAccountsQuery;
use Konventix\Commerce\Settlement\Mollie\MollieApi;
use Konventix\Commerce\Settlement\Mollie\MolliePaymentSnapshot;
use Konventix\Commerce\Settlement\SettlementProviders;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * Mollie's notification endpoint (ADR-0039's fetch-back model): the request
 * body is an untrusted hint and is deliberately ignored. The route carries
 * our `Payment` ULID; the handler re-reads that payment's *stored* Mollie id
 * from the API with the brand's own key and follows whatever Mollie says.
 * A forged call can therefore, at worst, make us re-read real state.
 *
 * ADR-0057 point 7 narrows the old guard rather than removing it: a
 * notification for a payment that is no longer pending used to return
 * before reading anything, which dropped every chargeback Mollie notifies
 * on the *paid* payment. The guard now protects only the settlement
 * transitions — a succeeded or already-reversed payment is still fetched,
 * and its chargebacks and refunds are read from the same snapshot.
 *
 * Unknown and terminally failed payments answer 200: Mollie retries non-2xx
 * responses, and neither case is fixed by retrying.
 */
class MollieWebhookController
{
    /**
     * `Mollie\Api\Types\RefundStatus::REFUNDED` — the only status where
     * the amount has been transferred to the payer (SDK v3.13, which also
     * exposes it as `Refund::isTransferred()`).
     */
    private const string MOLLIE_REFUND_TRANSFERRED = 'refunded';

    public function __invoke(
        string $payment,
        MollieApi $mollie,
        ActionDispatcher $dispatcher,
    ): JsonResponse {
        // The body is an untrusted hint and is ignored (ADR-0039); what the
        // route names is re-read from Mollie, and what that says is recorded
        // as `commerce:webhook-mollie` (ADR-0015).
        $system = $dispatcher->as(Actor::system('commerce:webhook-mollie'));

        $row = $system->query(WebhookPaymentsQuery::class, SettlementProviders::MOLLIE)->whereKey($payment)->first();

        if ($row === null || $row->external_id === null || ! $this->isLive($row)) {
            return response()->json(['received' => true]);
        }

        $account = $system->query(WebhookSettlementAccountsQuery::class)->find($row->settlement_account_id);
        $apiKey = $account?->credentials['api_key'] ?? null;

        if (! is_string($apiKey) || $apiKey === '') {
            // The account was disconnected between checkout and webhook;
            // without its key the truth cannot be read. 200 — retrying
            // will not restore the credentials.
            return response()->json(['received' => true]);
        }

        $snapshot = $mollie->fetchPayment($row->external_id, $apiKey);

        // A superseded attempt (D-CHK-02) is only marked here, not closed at
        // Mollie: a payer who kept its page open can still pay it, and that
        // money settles exactly as for the current attempt. Its failure or
        // expiry is silent — `RecordPaymentFailure` only moves `pending`.
        if ($row->status->isOpenAtProvider()) {
            match ($snapshot->status) {
                'paid' => $system->dispatch(RecordPaymentSuccess::class, $row),
                'failed' => $system->dispatch(RecordPaymentFailure::class, $row, 'failed'),
                'canceled' => $system->dispatch(RecordPaymentFailure::class, $row, 'canceled'),
                'expired' => $system->dispatch(RecordPaymentFailure::class, $row, 'expired', expired: true),
                // open / pending / authorized: nothing decided yet.
                default => null,
            };

            $row->refresh();
        }

        if ($row->status === PaymentStatus::Succeeded || $row->status === PaymentStatus::Reversed) {
            $this->recordReversals($row, $snapshot, $system);
        }

        return response()->json(['received' => true]);
    }

    /**
     * A payment that failed or expired can never be reversed, and settling
     * it is over: those two answer 200 without an API call, as they always
     * did. A superseded one (D-CHK-02) is still open at Mollie.
     */
    private function isLive(Payment $row): bool
    {
        return $row->status->isOpenAtProvider()
            || $row->status === PaymentStatus::Succeeded
            || $row->status === PaymentStatus::Reversed;
    }

    /**
     * Every chargeback is a `return`, final on arrival and keyed by its own
     * `chb_…` id, so a repeated notification converges on one row. A refund
     * is only ours if `RefundOrder` made it, and that Action leaves the
     * order `refunded` inside the same transaction as the provider call —
     * so a refund found beside a still-`paid` order is the operator acting
     * in Mollie's dashboard (ADR-0057 point 1).
     */
    private function recordReversals(
        Payment $row,
        MolliePaymentSnapshot $snapshot,
        ActionDispatcher $system,
    ): void {
        foreach ($snapshot->chargebacks as $chargeback) {
            $system->dispatch(
                RecordPaymentReversal::class,
                payment: $row,
                kind: ReversalKind::Return,
                status: ReversalStatus::Final,
                amount: $chargeback['amount'],
                currency: $row->currency,
                providerReference: $chargeback['id'],
                reasonCode: $chargeback['reason'],
                feeAmount: null,
                occurredAt: $this->occurredAt($chargeback['createdAt']),
            );

            $row->refresh();
        }

        if ($snapshot->refunds === []) {
            return;
        }

        // Escapes BrandScope explicitly (ADR-0010) inside the Query: webhooks
        // arrive on the stateless api surface, where no brand is resolved
        // from the host.
        $order = $system->query(WebhookOrdersQuery::class)->find($row->order_id);

        if ($order === null || $order->status !== OrderStatus::Paid) {
            return;
        }

        foreach ($snapshot->refunds as $refund) {
            // Only money that actually reached the payer is a reversal.
            // `queued`, `pending` and `processing` have not moved yet and
            // may still be cancelled; `failed` and `canceled` never will.
            // Recording one of those would set the order to `refunded` and
            // issue a credit note for a refund the bank never made.
            if ($refund['status'] !== self::MOLLIE_REFUND_TRANSFERRED) {
                continue;
            }

            $system->dispatch(
                RecordPaymentReversal::class,
                payment: $row,
                kind: ReversalKind::ExternalRefund,
                status: ReversalStatus::Final,
                amount: $refund['amount'],
                currency: $row->currency,
                providerReference: $refund['id'],
                reasonCode: $refund['reason'],
                feeAmount: null,
                occurredAt: $this->occurredAt($refund['createdAt']),
            );

            $row->refresh();
        }
    }

    /**
     * Mollie dates every resource in ISO-8601. An unparsable or missing one
     * must not lose the reversal, so the moment we read it is the fallback.
     */
    private function occurredAt(string $createdAt): Carbon
    {
        try {
            return Carbon::parse($createdAt);
        } catch (InvalidFormatException) {
            return Carbon::now();
        }
    }
}
