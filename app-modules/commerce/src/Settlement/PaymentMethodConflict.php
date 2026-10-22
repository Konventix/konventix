<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement;

use Konventix\Commerce\Models\CartLine;
use Konventix\Platform\Pricing\PaymentMethodKeys;

/**
 * The sentence for a cart whose lines share no payment method (ADR-0091
 * point 4, D-COM-38): which items need which method, and that they are to be
 * checked out separately, because a cart is one order with one route
 * (ADR-0046, ADR-0047 point 4). The refusal itself is ADR-0081 point 3's — no
 * selectable account — and this is what it says when the brand does have
 * accounts and the lists took them all.
 *
 * Pure: what a line allows is its list read against the methods the cart
 * could offer — the accounts that stand after the existing narrowings, and
 * `invoice`, which a list may hold and which the cart offers itself when
 * every line lists it (#619). A line with no list allows the accounts, never
 * invoice. Two cases
 * are told apart because the advice differs:
 *
 * - an item that allows nothing the cart could offer cannot be paid at all
 *   here, whatever else is in the cart — splitting does not help it;
 * - items that each allow something, yet nothing in common, are the mixed
 *   cart the decision is about: grouped by what they allow, to be paid apart.
 *
 * Null when the lines do share a method (so the empty offer is not their
 * doing: a brand with no account) or when no account stands at all; a cart
 * every line of which allows invoice is offered it and never gets here
 * (`OfferedSettlementAccounts::conflictForCart()`).
 */
final class PaymentMethodConflict
{
    /**
     * @param  iterable<CartLine>  $lines  the cart's live lines
     * @param  list<string>  $available  the list keys the accounts that the existing narrowings leave answer to
     */
    public static function messageFor(iterable $lines, array $available): ?string
    {
        $everyAccount = PaymentMethodKeys::ordered($available);

        if ($everyAccount === []) {
            return null;
        }

        $offerable = PaymentMethodKeys::ordered([...$everyAccount, PaymentMethodKeys::INVOICE]);

        /** @var list<array{label: string, listed: list<string>|null, allowed: list<string>}> $items */
        $items = [];

        foreach ($lines as $line) {
            $listed = $line->allowedPaymentMethods();

            $items[] = [
                'label' => $line->label,
                'listed' => $listed === null ? null : PaymentMethodKeys::ordered($listed),
                'allowed' => $listed === null ? $everyAccount : array_values(array_intersect($offerable, $listed)),
            ];
        }

        if ($items === [] || array_intersect(...array_column($items, 'allowed')) !== []) {
            return null;
        }

        $unpayable = array_filter($items, static fn (array $item): bool => $item['allowed'] === []);

        if ($unpayable !== []) {
            return __('What these items allow is not offered for this order, so they cannot be paid: :items. Please contact the organizer.', [
                'items' => self::groups($unpayable, 'listed'),
            ]);
        }

        return __('These items share no payment method, so they cannot be paid in one order: :items. Please check them out separately.', [
            'items' => self::groups($items, 'allowed'),
        ]);
    }

    /**
     * Items that allow the same methods, named together with those methods:
     * "“A”, “B” (Stripe, Bank transfer); “C” (Invoice)".
     *
     * @param  array<int, array{label: string, listed: list<string>|null, allowed: list<string>}>  $items
     * @param  'listed'|'allowed'  $methods  which list to print
     */
    private static function groups(array $items, string $methods): string
    {
        $groups = [];

        foreach ($items as $item) {
            $keys = $item[$methods] ?? [];
            $groups[implode(',', $keys)]['keys'] = $keys;
            $groups[implode(',', $keys)]['labels'][$item['label']] = true;
        }

        return implode('; ', array_map(
            static fn (array $group): string => implode(', ', array_map(
                static fn (string $label): string => __('“:label”', ['label' => $label]),
                array_keys($group['labels']),
            )).' ('.implode(', ', array_map(ProviderLabels::labelFor(...), $group['keys'])).')',
            array_values($groups),
        ));
    }
}
