<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Commerce\Data\PaymentSnapshotData;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Settlement\ProviderLabels;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\MovesMoney;
use Konventix\Platform\Locales\Locales;

/**
 * An invoice issued open is paid later (spec 2026-09-24 §4.3): the bank
 * transfer's placement Rechnung (ADR-0071 point 5), or an `invoice`-settled
 * order's. The payment snapshot is written onto the row exactly once — the
 * same four fields `IssueInvoice` writes for an invoice issued paid — and
 * nothing else changes. The archived document is not re-rendered
 * (ADR-0031); `document_*` stay as sealed.
 *
 * Idempotent: an invoice already paid is returned untouched, so a replayed
 * `OrderPaid` or a second settlement cannot move `paid_at`.
 *
 * `paid_via` is translated in the invoice's own locale, as `IssueInvoice`
 * does, so the row never speaks two languages.
 */
final class MarkInvoicePaid implements AuthorizesRows, AuthorizingAction, MovesMoney
{
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::IssueInvoices;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    public function __construct(private readonly Locales $locales) {}

    public function handle(Invoice $invoice, PaymentSnapshotData $paid): Invoice
    {
        return DB::transaction(function () use ($invoice, $paid): Invoice {
            $locked = Invoice::withoutBrandScope()->whereKey($invoice->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->isPaid()) {
                return $locked;
            }

            $locked->forceFill([
                'paid_at' => $paid->paidAt,
                'paid_via' => $this->locales->within($locked->locale, fn (): string => ProviderLabels::labelWithMethod($paid->provider, $paid->method)),
                'paid_provider' => $paid->provider,
                'paid_method' => $paid->method,
                'payment_reference' => $paid->paymentReference,
            ])->save();

            return $locked;
        });
    }
}
