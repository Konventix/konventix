<?php

declare(strict_types=1);

namespace Konventix\Event\Data;

use Konventix\Event\Models\LppsBrandSettings;
use Spatie\LaravelData\Attributes\Validation\BooleanType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A brand's LAN Party Publishing settings form (D-PUB-02, #757): the switch
 * and the organisation's two community links. The links are https only and
 * must sit on the service they name (Steam's community, Discord's invite
 * hosts): a directory prints them as the brand's own.
 */
#[TypeScript]
final class LppsBrandSettingsData extends Data
{
    public function __construct(
        #[Required, BooleanType]
        public readonly bool $enabled,

        #[Nullable, StringType, Max(255), Regex('#^https://(www\.)?steamcommunity\.com/\S+$#i')]
        public readonly ?string $steamGroupUrl = null,

        #[Nullable, StringType, Max(255), Regex('#^https://(www\.)?(discord\.gg|discord\.com)/\S+$#i')]
        public readonly ?string $discordInviteUrl = null,
    ) {}

    public static function ofRow(?LppsBrandSettings $settings): self
    {
        return new self(
            enabled: $settings->enabled ?? false,
            steamGroupUrl: $settings?->steam_group_url,
            discordInviteUrl: $settings?->discord_invite_url,
        );
    }
}
