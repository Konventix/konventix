<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One on-call exception row on the roster page: the range on the roster's
 * clock (`YYYY-MM-DD HH:MM`), who is on call in it (null: nobody, an explicit
 * gap) and whether it is running now.
 */
#[TypeScript]
final class OnCallOverrideData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $startsAt,
        public readonly string $endsAt,
        public readonly ?ChainMemberData $member,
        public readonly ?string $note,
        public readonly bool $active,
    ) {}
}
