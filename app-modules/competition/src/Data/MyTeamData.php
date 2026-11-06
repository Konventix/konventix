<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One team of the viewer on "My tournaments" (design §5.2): who is in it, the
 * code and join link only the captain sees, and the competitions it is
 * entered in.
 */
#[TypeScript]
final class MyTeamData extends Data
{
    /**
     * @param  array<int, MyTeamMemberData>  $members
     * @param  array<int, MyTeamEntryData>  $entries
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $eventId,
        public readonly ?string $eventTimezone,
        public readonly bool $isCaptain,
        public readonly ?string $inviteCode,
        /** The absolute join link and its QR code as SVG markup, for the captain (D-CMP-47). */
        public readonly ?string $joinUrl,
        public readonly ?string $joinQrSvg,
        #[DataCollectionOf(MyTeamMemberData::class)]
        public readonly array $members,
        #[DataCollectionOf(MyTeamEntryData::class)]
        public readonly array $entries,
    ) {}
}
