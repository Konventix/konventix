<?php

declare(strict_types=1);

namespace Konventix\Commerce\Enums;

use Konventix\Commerce\Data\PickupLineData;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Where a whole pickup order stands, as the pickup point's console filters it
 * (F5d, D-COM-24) — the order-level reading of its lines' `FulfillmentStatus`
 * and quantities, never stored anywhere, so it cannot disagree with them:
 *
 * - `Done`: nothing is left to hand over (every unit handed over or credited
 *   back by a refund).
 * - `PartiallyHandedOver`: some unit already left and some is still left.
 * - `Paid`: nothing left yet and at least one line that still has units to
 *   give out is `paid`, i.e. not packed — the packers' queue.
 * - `Prepared`: nothing left yet and every line with units to give out is
 *   packed and waits for the guest.
 *
 * The precedence is the order above: a partial handover shows as partial
 * whatever is left unpacked on its other lines.
 */
#[TypeScript]
enum PickupProgress: string
{
    case Paid = 'paid';
    case Prepared = 'prepared';
    case PartiallyHandedOver = 'partial';
    case Done = 'done';

    /**
     * @param  list<PickupLineData>  $lines  the goods lines of one order
     */
    public static function of(array $lines): self
    {
        $open = false;
        $handedOver = false;
        $unpacked = false;

        foreach ($lines as $line) {
            $handedOver = $handedOver || $line->handedOverQuantity > 0;

            if ($line->leftQuantity > 0) {
                $open = true;
                $unpacked = $unpacked || $line->status === FulfillmentStatus::Paid;
            }
        }

        return match (true) {
            ! $open => self::Done,
            $handedOver => self::PartiallyHandedOver,
            $unpacked => self::Paid,
            default => self::Prepared,
        };
    }

    /** Whether the order still has units to give out. */
    public function isOpen(): bool
    {
        return $this !== self::Done;
    }

    public function label(): string
    {
        return match ($this) {
            self::Paid => __('Paid'),
            self::Prepared => __('Prepared'),
            self::PartiallyHandedOver => __('Partly handed over'),
            self::Done => __('Done'),
        };
    }
}
