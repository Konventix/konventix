<?php

declare(strict_types=1);

namespace Konventix\Platform\Fulfillment;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Why {@see PickupHandover::handOver()} gave nothing out — a code the device
 * turns into its own sentence (the server's message, in the request's
 * language, is the fallback). The values are a contract with the entrance
 * app: add a case, never rename one.
 */
#[TypeScript]
enum PickupHandoverRefusal: string
{
    /** No module answers the contract. */
    case Unavailable = 'unavailable';

    /** No paid pickup order has this code at this brand and event. */
    case NotFound = 'not_found';

    /** The order stopped being paid (a refund or a reversal in between). */
    case NotPaid = 'not_paid';

    /** No line, or a quantity below one. */
    case NoLines = 'no_lines';

    /** A line that is not one of this order's goods lines. */
    case NotOfOrder = 'not_of_order';

    /** A line with nothing left to give out (credited back by a refund). */
    case NothingLeft = 'nothing_left';

    /** A line whose units have all left already. */
    case AlreadyHandedOver = 'already_handed_over';

    /** More units than are left. */
    case TooMany = 'too_many';

    /** A 16 or 18 line without the age confirmation (D-COM-33). */
    case AgeNotConfirmed = 'age_not_confirmed';

    /** A line moved since the caller looked: another handover went through first. */
    case Changed = 'changed';
}
