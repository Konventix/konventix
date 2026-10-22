<?php

declare(strict_types=1);

namespace Konventix\Resources\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Where a row ticket stands, as the organiser's Row tickets tab says it
 * (ADR-0090, design §7.4), read from the claim, its bookings, whether
 * Admission issued its tickets, and #614's projection of what an unconfirmed
 * registration waits for (`resource_claims.awaiting`, `RowAwaiting`):
 *
 * - `seated` — confirmed, the tickets exist; the holders pick;
 * - `held` — the checkout holds the row on its clock;
 * - `awaiting_approval`, `awaiting_invoice`, `awaiting_transfer` (with its
 *   due day), `awaiting_door_payment` — the row is kept while the
 *   registration waits; only a person ends that (D-RES-10);
 * - `awaiting_confirmation` / `awaiting_payment` — the same without the
 *   projection's reason (a claim from before it, or one it does not name):
 *   held without a clock, or confirmed by a deferral with no ticket yet;
 * - `without_row` — the claim holds no row (R1), the organiser moves it.
 */
#[TypeScript]
enum RowTicketStatus: string
{
    case Seated = 'seated';
    case Held = 'held';
    case AwaitingApproval = 'awaiting_approval';
    case AwaitingInvoice = 'awaiting_invoice';
    case AwaitingTransfer = 'awaiting_transfer';
    case AwaitingDoorPayment = 'awaiting_door_payment';
    case AwaitingConfirmation = 'awaiting_confirmation';
    case AwaitingPayment = 'awaiting_payment';
    case WithoutRow = 'without_row';
}
