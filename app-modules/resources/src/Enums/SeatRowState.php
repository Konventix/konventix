<?php

declare(strict_types=1);

namespace Konventix\Resources\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the editor shows of a row (ADR-0090, design §4.4), read from the
 * projection: `Empty` — no row claim holds it; `Held` — a claim holds it and
 * at least one of the claim's bookings is still on its clock (a checkout in
 * progress); `Booked` — a claim holds it otherwise (confirmed, awaiting a
 * payment or an approval, or waiting for a row again). Only `Empty` rows may
 * be changed freely (`row_booked`).
 */
#[TypeScript]
enum SeatRowState: string
{
    case Empty = 'empty';
    case Held = 'held';
    case Booked = 'booked';
}
