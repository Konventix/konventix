<?php

declare(strict_types=1);

namespace Konventix\Commerce\Enums;

/**
 * How money reached the operator when a person booked it by hand or at the
 * desk (#359) — distinct from the settlement provider, which says which
 * route the order was set up on. Stored short and stable in
 * `payments.method` (string 16); null on payments that predate the column
 * and on PSP payments, where the provider says it all.
 */
enum PaymentMethod: string
{
    case BankTransfer = 'bank_transfer';
    case Cash = 'cash';
    case CardTerminal = 'card_terminal';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::BankTransfer => __('Bank transfer'),
            self::Cash => __('Cash'),
            self::CardTerminal => __('Card terminal (SumUp)'),
            self::Other => __('Other'),
        };
    }
}
