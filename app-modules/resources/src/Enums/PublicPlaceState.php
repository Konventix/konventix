<?php

declare(strict_types=1);

namespace Konventix\Resources\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the public seat plan says about one place (D-RES-07): free, occupied
 * or blocked — and never by whom. The picker's `PlaceState` splits a taken
 * place into held (a cart in progress) and booked and has `mine`; none of
 * that is a stranger's business, so a held place reads as occupied and the
 * viewer's own place is the client's business (the own-seat endpoint).
 */
#[TypeScript]
enum PublicPlaceState: string
{
    case Free = 'free';
    case Occupied = 'occupied';
    case Blocked = 'blocked';
}
