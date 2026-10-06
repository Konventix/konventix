<?php

declare(strict_types=1);

namespace Konventix\Community\Data;

use Konventix\Community\Models\CommunityMember;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One blocked profile on one brand in the console list (#110). `id` is the
 * person's account ULID; the row's key in the table is brand + person.
 */
#[TypeScript]
final class HiddenProfileData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $brandId,
        public readonly string $brandName,
        public readonly string $username,
        public readonly string $displayName,
        public readonly string $hiddenAt,
        public readonly ?string $hiddenReason,
    ) {}

    /**
     * @param  CommunityMember  $member  as selected by `HiddenProfilesQuery` (with `username` and `display_name`)
     */
    public static function ofMember(CommunityMember $member, string $brandName): self
    {
        return new self(
            id: $member->user_id,
            brandId: $member->brand_id,
            brandName: $brandName,
            username: (string) $member->getAttribute('username'),
            displayName: (string) $member->getAttribute('display_name'),
            hiddenAt: $member->hidden_at?->toIso8601String() ?? now()->toIso8601String(),
            hiddenReason: $member->hidden_reason,
        );
    }
}
