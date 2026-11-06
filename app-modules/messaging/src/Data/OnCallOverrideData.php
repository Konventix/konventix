<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Carbon\CarbonImmutable;
use Konventix\Messaging\Models\OnCallOverride;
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

    /**
     * @param  iterable<OnCallOverride>  $overrides
     * @param  \Closure(string): ChainMemberData  $member  the person behind a user id
     * @return list<self>
     */
    public static function ofOverrides(iterable $overrides, string $zone, CarbonImmutable $now, \Closure $member): array
    {
        $rows = [];

        foreach ($overrides as $override) {
            $rows[] = new self(
                id: $override->id,
                startsAt: $override->starts_at->setTimezone($zone)->toIso8601String(),
                endsAt: $override->ends_at->setTimezone($zone)->toIso8601String(),
                member: $override->user_id === null ? null : $member($override->user_id),
                note: $override->note,
                active: $override->starts_at->lte($now),
            );
        }

        return $rows;
    }
}
