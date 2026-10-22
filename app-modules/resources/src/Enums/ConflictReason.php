<?php

declare(strict_types=1);

namespace Konventix\Resources\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Why a save conflicts with an occupying booking (design §6.3). Moving a
 * place or changing its label, shape or ref is never a conflict.
 *
 * `RowBooked` (ADR-0090, design §4.3) is the one reason with no `release`
 * resolution: the save would add a place to, take one from, delete, block or
 * recategorise a place of a row that a row claim holds. A row ticket is
 * moved, never thinned, so the organiser moves the ticket first.
 */
#[TypeScript]
enum ConflictReason: string
{
    case Deleted = 'deleted';
    case CategoryChanged = 'category_changed';
    case Blocked = 'blocked';
    case RowBooked = 'row_booked';
}
