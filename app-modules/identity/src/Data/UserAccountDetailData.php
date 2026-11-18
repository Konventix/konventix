<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Konventix\Platform\Data\AccountFootprintLine;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Everything the console's account page shows beside the edit form (#800):
 * what the person set, how they sign in, what is linked and what they have
 * done on the platform, within the viewer's reach.
 */
#[TypeScript]
final class UserAccountDetailData extends Data
{
    /**
     * @param  list<UserLinkedAccountLineData>  $linkedAccounts
     * @param  list<AccountFootprintLine>  $footprint
     */
    public function __construct(
        public readonly UserProfileDetailData $profile,
        public readonly UserSettingsDetailData $settings,
        public readonly UserSecurityDetailData $security,
        #[DataCollectionOf(UserLinkedAccountLineData::class)]
        public readonly array $linkedAccounts,
        #[DataCollectionOf(AccountFootprintLine::class)]
        public readonly array $footprint,
    ) {}
}
