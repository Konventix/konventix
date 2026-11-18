<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One social link of an account's profile: the network key and the address the person entered. */
#[TypeScript]
final class UserSocialLinkData extends Data
{
    public function __construct(
        public readonly string $network,
        public readonly string $url,
    ) {}
}
