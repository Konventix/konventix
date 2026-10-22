<?php

declare(strict_types=1);

namespace Konventix\Commerce\Fulfillment;

use Konventix\Platform\Operators\OperatorSettings;
use RuntimeException;

/**
 * Where a `pickup` order is collected (D-COM-28, ADR-0087): the operator's
 * own postal address — the legal seller identity an invoice names, read
 * through Platform's `OperatorSettings` doorway (Commerce never reads the
 * operator row). One line per part, empty parts left out; an empty list
 * when the brand has no operator or the operator has no address yet, which
 * the pages say in words of their own.
 */
final class OperatorPickupAddress
{
    public function __construct(private readonly OperatorSettings $operatorSettings) {}

    /**
     * @return list<string>
     */
    public function linesFor(string $brandId): array
    {
        try {
            $seller = $this->operatorSettings->sellerForBrand($brandId);
        } catch (RuntimeException) {
            return [];
        }

        if ($seller->addressLine === null && $seller->city === null) {
            return [];
        }

        return array_values(array_filter([
            $seller->legalName,
            $seller->addressLine,
            trim(($seller->postalCode ?? '').' '.($seller->city ?? '')),
        ], static fn (?string $part): bool => $part !== null && trim($part) !== ''));
    }
}
