<?php

declare(strict_types=1);

namespace Konventix\Resources\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Why a row ticket holds its row without its registration being confirmed
 * (#614, design §8; `resource_claims.awaiting`): `Approval` — an organiser has
 * not decided; `BankTransfer` and `OnSite` — an unpaid deferral (ADR-0071),
 * the transfer with a due day, the entrance without one; `Invoice` — an invoice
 * type waiting for its payment. Nothing here ends by itself (D-RES-10): the
 * organiser's pending list shows them and links the hand-cancellation lists.
 */
#[TypeScript]
enum RowAwaiting: string
{
    case Approval = 'approval';
    case BankTransfer = 'bank_transfer';
    case OnSite = 'on_site';
    case Invoice = 'invoice';

    /**
     * The reason a deferral's provider names (Registration's
     * `RegistrationAwaitingDeferredSettlement::$provider`), or null for one
     * this module does not know.
     */
    public static function ofProvider(string $provider): ?self
    {
        return match ($provider) {
            'bank_transfer' => self::BankTransfer,
            'on_site' => self::OnSite,
            'invoice' => self::Invoice,
            default => null,
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $reason): string => $reason->value, self::cases());
    }
}
