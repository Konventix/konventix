<?php

declare(strict_types=1);

namespace Konventix\Commerce\Enums;

use Konventix\Platform\Permissions\DeclaresOperatorOnlyCapabilities;

/**
 * The capability catalogue this module owns (ADR-0013, SPEC.md
 * "Capabilities"). This is the source of truth for what Commerce can grant;
 * role → permission assignment is per-brand data, not code.
 *
 * `BookManualPayment` and `ManageSettlementAccount` are deliberately separate
 * cases: one is day-to-day treasury work, the other changes where a brand's
 * money goes (SPEC.md "Capabilities").
 *
 * `ManageBrandSettings` is brand policy (how long a reversed payment may go
 * unpaid) that a brand role may hold, unlike `ManageSettlementAccount`, which
 * changes where the money goes and stays operator-only. `ManageWaitingRoom`
 * is the shop's queue tuning, split off `ManageProducts` so it can be granted
 * on its own. `ManageCoupons` was `ManageVouchers` (renamed before any use).
 *
 * Picked up by `permissions:sync` (ADR-0013); add a case and re-sync — never
 * create permission rows by hand.
 */
enum Permission: string implements DeclaresOperatorOnlyCapabilities
{
    case ViewOrders = 'commerce.view-orders';
    case ViewInvoices = 'commerce.view-invoices';
    case IssueInvoices = 'commerce.issue-invoices';
    case CancelInvoices = 'commerce.cancel-invoices';
    case BookManualPayment = 'commerce.book-manual-payment';
    case IssueRefunds = 'commerce.issue-refunds';
    case IssueCreditNotes = 'commerce.issue-credit-notes';
    case RunDunning = 'commerce.run-dunning';
    case ManageCoupons = 'commerce.manage-coupons';
    case ManageSettlementAccount = 'commerce.manage-settlement-account';
    case ManageBrandSettings = 'commerce.manage-brand-settings';
    case ExportBookkeeping = 'commerce.export-bookkeeping';
    case ViewProducts = 'commerce.view-products';
    case ManageProducts = 'commerce.manage-products';
    case ManageWaitingRoom = 'commerce.manage-waiting-room';

    /**
     * Cases only the operator may hold (#163, D-CON-05): never in a brand
     * default role, refused on any brand-scoped role.
     */
    public static function operatorOnly(): array
    {
        return [
            self::ManageSettlementAccount, self::ExportBookkeeping,
        ];
    }
}
