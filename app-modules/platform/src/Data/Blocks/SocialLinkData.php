<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Blocks;

use Konventix\Platform\Links\LinkTarget;
use Spatie\LaravelData\Attributes\Validation\In;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One entry in a `social-links` block: a network, its destination, and an
 * optional display label.
 */
#[TypeScript]
final class SocialLinkData extends Data
{
    public const array NETWORKS = ['github', 'x', 'facebook', 'instagram', 'youtube', 'twitch', 'discord', 'mastodon', 'linkedin', 'website'];

    public function __construct(
        #[Required, StringType, In(['github', 'x', 'facebook', 'instagram', 'youtube', 'twitch', 'discord', 'mastodon', 'linkedin', 'website'])]
        public readonly string $network,
        // Same rule as FooterLinkData's `url` (`LinkTarget`): a path, an
        // http(s) or mailto link, or one of the fixed app schemes — never a
        // `javascript:` destination in a link every visitor clicks.
        #[Required, StringType, Max(2048), Regex(LinkTarget::PATTERN)]
        public readonly string $url,
        #[Nullable, StringType, Max(40)]
        public readonly ?string $label = null,
    ) {}
}
