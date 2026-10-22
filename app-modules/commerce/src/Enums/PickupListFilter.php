<?php

declare(strict_types=1);

namespace Konventix\Commerce\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Which pickup orders the console lists (F5d): the open ones by default —
 * everything with a unit left to hand over — or one step of
 * `PickupProgress`, or all of them. Read from the request's `status`; an
 * unknown value falls back to `Open`, so a stale link never shows an empty
 * page.
 */
#[TypeScript]
enum PickupListFilter: string
{
    case Open = 'open';
    case Paid = 'paid';
    case Prepared = 'prepared';
    case PartiallyHandedOver = 'partial';
    case Done = 'done';
    case All = 'all';

    public static function fromRequest(?string $value): self
    {
        return self::tryFrom((string) $value) ?? self::Open;
    }

    public function matches(PickupProgress $progress): bool
    {
        return match ($this) {
            self::All => true,
            self::Open => $progress->isOpen(),
            self::Paid => $progress === PickupProgress::Paid,
            self::Prepared => $progress === PickupProgress::Prepared,
            self::PartiallyHandedOver => $progress === PickupProgress::PartiallyHandedOver,
            self::Done => $progress === PickupProgress::Done,
        };
    }
}
