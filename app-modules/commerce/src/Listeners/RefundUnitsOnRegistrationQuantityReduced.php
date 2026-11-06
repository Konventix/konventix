<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Konventix\Commerce\Actions\RefundOrder;
use Konventix\Commerce\Data\CreditNoteLineSelectionData;
use Konventix\Commerce\Enums\OperationsNoticeKind;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Exceptions\RefundOutcomeUnclearException;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Notices\OperationsNotices;
use Konventix\Commerce\Operations\AdminUrl;
use Konventix\Commerce\Refunds\ResolveCreditNoteLines;
use Konventix\Commerce\Settlement\SettlementInstructions;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Money\MoneyActor;
use Konventix\Registration\Events\RegistrationQuantityReduced;
use Throwable;

/**
 * D-REG-15: a confirmed registration bought fewer units, so the money for
 * exactly those units goes back. Registration acts, Commerce reacts —
 * ADR-0004 forbids the other direction, and this is the same way
 * `RegistrationSettlementRequested` already runs.
 *
 * **Queued, with `$afterCommit`, and that is the ordering mechanism.**
 * `RegistrationQuantityReduced` is emitted inside
 * `ReduceRegistrationQuantity`'s transaction, and Admission's listener on
 * the same event is synchronous and throws when fewer than N admissions are
 * free. `afterCommit` hands this job's push to the transaction manager,
 * which drops it when that transaction rolls back — so a refused revocation
 * refunds nothing, and neither module has to know the other exists.
 * Handling is off-request for the ordinary reason too: an operator pressing
 * "reduce" must not wait on a PSP round trip.
 *
 * **What is refunded.** The order line that settles this registration —
 * `settles_kind: 'registration'` with the registration's own ULID as
 * `settles_ref`, which both a direct registration order and a cart order
 * write (`PlaceOrderFromSettlementRequest`, `PlaceOrderFromCart`). Since
 * D-0.8.2-1 that is said the way every partial credit note says it: **this
 * line, this many units** (`CreditNoteLineSelectionData`), handed to
 * `RefundOrder`, which resolves it through `ResolveCreditNoteLines` and
 * `TaxCalculator::lineAtRate()` — the removed units' pro-rated share of
 * `line_net` (`unit_amount_net × units` for an undiscounted line) plus tax at
 * the **line's own** `tax_rate` (see `ResolveCreditNoteLines::previewLine()`),
 * never a re-resolution of the tax class,
 * because the rate is a settlement-time snapshot (ADR-0017) and an order
 * refunded next year must be refunded at the rate it was charged at.
 *
 * The amounts are unchanged; what changed is that this listener no longer
 * carries its own copy of the calculator's arithmetic, and that the units it
 * credits land in `credit_note_lines`. Both matter. One rounding policy
 * cannot drift from itself, and a reduction now takes part in the per-line
 * credited-quantity ledger — so a later console partial cannot credit units
 * of this line that this refund already sent back while the invoice's total
 * still has room for them.
 *
 * The cap against the line's own quantity stays (`min()`): Registration
 * counts units of a registration and this counts units of the line that
 * settled it, and the two can legitimately differ. It is a cap on what is
 * *asked for*, not on what is credited — the per-line guard downstream
 * refuses rather than clamps once the ledger says there is not that much
 * left.
 *
 * **No order, no refund.** A `free` or `external` registration never caused
 * a Commerce record (ADR-0026), and an unpaid one has nothing to send back.
 * Either way the reduction still happened — the seat and the admissions are
 * already gone — so this is a no-op, not a failure.
 *
 * **A refusal is an operator's problem, not a lost job.** By the time this
 * runs the reduction is committed and nobody is watching a request, so a
 * provider refusal or a check-in refusal becomes a `commerce.operations`
 * notice (ADR-0057 point 8) and the job is not retried into a second refund
 * attempt. The money is then sent back by hand in the provider's dashboard,
 * which `RecordPaymentReversal`'s `external_refund` path already records.
 *
 * **An unknown outcome is the same notice with the opposite advice (#744).**
 * `RefundOutcomeUnclearException` (the provider did not answer, or the books
 * failed after it did) means the money may already have gone back, so the
 * notice says to look in the provider's dashboard *before* sending anything.
 * Nothing retries it: the exception is caught here, and `$tries = 1` keeps a
 * worker that died mid-call (or a failing notice) from running the job a
 * second time. A token's ledger refuses that repeat; the system has no ledger,
 * so for a console reduction this is what stops a second payment. Replaying the
 * event by hand after an unclear outcome would still ask the provider again,
 * which is why the notice says to send nothing.
 */
final class RefundUnitsOnRegistrationQuantityReduced implements ShouldQueue
{
    use InteractsWithQueue;

    /**
     * Load-bearing (see the docblock): the push waits for the outermost
     * transaction, so Admission's refusal — which rolls that transaction
     * back — takes this job with it.
     */
    public bool $afterCommit = true;

    /**
     * One attempt, whatever the supervisor says (#744): a second run after the
     * provider may have been asked would refund again. `retry_after` (90 s) is
     * above the PSP clients' total timeout, so a slow call is not handed to a
     * second worker, and a job that died mid-call fails instead of re-running.
     */
    public int $tries = 1;

    private const string KIND_REGISTRATION = 'registration';

    /**
     * The refund's reason code on `OrderRefunded` and in the audit trail.
     * Deliberately not one of `RefundReason`'s cases: that enum closes the
     * *console's* vocabulary for a whole-order refund, and this refund has
     * no console form behind it.
     */
    public const string REASON_QUANTITY_REDUCED = 'registration-quantity-reduced';

    public function __construct(
        private readonly ActionDispatcher $dispatcher,
        private readonly ResolveCreditNoteLines $resolveCreditNoteLines,
        private readonly AuditRecorder $auditRecorder,
        private readonly OperationsNotices $notices,
        private readonly AdminUrl $adminUrl,
    ) {}

    public function handle(RegistrationQuantityReduced $event): void
    {
        $line = $this->settlingLine($event);

        if ($line === null) {
            return;
        }

        /** @var Order|null $order */
        $order = Order::withoutBrandScope()->find($line->order_id);

        if ($order === null || $order->status !== OrderStatus::Paid) {
            // Nothing settled yet, or the order is already gone. The
            // reduction stands regardless; there is simply no money to
            // return.
            return;
        }

        $units = min($event->removedUnits, $line->quantity);

        // The pro-rated price the buyer paid for these units (spec §7) — the
        // same rule `RefundOrder` resolves the selection with below, so the
        // audit entry and the operator notice name the amount that moves.
        $credited = $this->resolveCreditNoteLines->previewLine($line, $units);

        if ($credited->lineGross === '0.00') {
            return;
        }

        try {
            $this->dispatcher->as(Actor::system('commerce:quantity-reduced'))->dispatch(
                RefundOrder::class,
                order: $order,
                reasonCode: self::REASON_QUANTITY_REDUCED,
                reasonNote: $event->reasonCode,
                reductionKey: $event->reductionId,
                registrationId: $event->registrationId,
                units: $event->removedUnits,
                // The selection *is* the amount (D-0.8.2-1): `RefundOrder`
                // resolves it to the gross it asks the provider for and
                // `IssueCreditNote` to the net and tax the document states,
                // so all three come from one computation rather than from
                // this listener and that Action separately.
                creditLines: [new CreditNoteLineSelectionData(
                    orderLineId: (string) $line->getKey(),
                    quantity: $units,
                )],
                chargeTo: $event->reducedByTokenId === null ? null : MoneyActor::token($event->reducedByTokenId),
            );

            // The explicit half of the audit trail (Round 6, D-BATCH), the
            // same call `OrderAdminController::refund()` makes for the whole
            // refund: no event here is an `AuditableEvent`, and a partial
            // refund leaves the order `paid`, so without this row nothing in
            // the trail would say money left this order at all. `actorUserId`
            // is the operator who made the reduction, carried on the event —
            // the job itself has none.
            $this->auditRecorder->record(
                action: 'commerce.order.units-refunded',
                subjectId: $order->getKey(),
                brandId: $order->brand_id,
                context: [
                    'registration_id' => $event->registrationId,
                    'reduction_id' => $event->reductionId,
                    'units' => $event->removedUnits,
                    'amount' => $credited->lineGross,
                    'amount_net' => $credited->lineNet,
                    'amount_tax' => $credited->lineTax,
                    'currency' => $order->currency,
                ],
                actorUserId: $event->reducedByUserId,
            );
        } catch (Throwable $exception) {
            $this->notifyOperators($event, $order, $credited->lineGross, $exception);

            Log::error($exception instanceof RefundOutcomeUnclearException
                ? 'The refund for a reduced registration has an unknown outcome at the provider; a person must check before anything is sent again (#744).'
                : 'The refund for a reduced registration did not go through; the reduction stands (D-REG-15).', [
                    'order_id' => $order->id,
                    'brand_id' => $order->brand_id,
                    'registration_id' => $event->registrationId,
                    'reduction_id' => $event->reductionId,
                    'amount' => $credited->lineGross,
                    'reason' => $exception->getMessage(),
                ]);
        }
    }

    /**
     * The one line that settles this registration. Both order shapes write
     * the pair, so no `settles_type` branch is needed here — and a cart
     * order that bought two different registrations has one line each.
     */
    private function settlingLine(RegistrationQuantityReduced $event): ?OrderLine
    {
        return OrderLine::withoutBrandScope()
            ->where('brand_id', $event->brandId)
            ->where('settles_kind', self::KIND_REGISTRATION)
            ->where('settles_ref', $event->registrationId)
            ->orderBy('position')
            ->first();
    }

    /**
     * ADR-0057 point 8: the operator's half. Same topic, same template and
     * the same absolute admin link every other `NotifyOperatorsOn*` uses,
     * raised as `commerce.unit-refund-failed` on Messaging's chains (D-NTF-09,
     * #649 AP5). Dedupe key `unit-refund-failed:{reductionId}`: one notice per
     * reduction, however often the job behind it runs.
     */
    private function notifyOperators(
        RegistrationQuantityReduced $event,
        Order $order,
        string $gross,
        Throwable $exception,
    ): void {
        $orderNumberShort = SettlementInstructions::orderReference($order);

        if ($exception instanceof RefundOutcomeUnclearException) {
            $title = "Erstattung unklar: Bestellung {$orderNumberShort}";
            $detail = sprintf(
                '%s. Für %d entfallene Einheit(en) sollten %s %s erstattet werden, aber der Zahlungsanbieter hat nicht geantwortet oder die Erstattung konnte nicht erfasst werden. Sie ist möglicherweise durchgegangen. Zuerst im Dashboard des Anbieters prüfen und nichts erneut schicken. Die Reduzierung selbst steht.',
                $title,
                $event->removedUnits,
                $gross,
                $order->currency,
            );
            $this->notices->raiseNotice(OperationsNoticeKind::UnitRefundFailed, $event->brandId, $order->id, $event->reductionId, $title, $detail, $this->adminUrl->to($event->brandId, 'admin.orders.show', ['order' => $order->id]));

            return;
        }

        $title = "Erstattung offen: Bestellung {$orderNumberShort}";
        $detail = sprintf(
            '%s. %s %s für %d entfallene Einheit(en) konnten nicht erstattet werden: %s Die Reduzierung selbst steht; das Geld muss im Dashboard des Anbieters zurückgeschickt werden.',
            $title,
            $gross,
            $order->currency,
            $event->removedUnits,
            $exception->getMessage(),
        );

        $url = $this->adminUrl->to($event->brandId, 'admin.orders.show', ['order' => $order->id]);

        $this->notices->raiseNotice(OperationsNoticeKind::UnitRefundFailed, $event->brandId, $order->id, $event->reductionId, $title, $detail, $url);
    }
}
