<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Konventix\Identity\Models\SocialIdentity;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One linked social account of an account as the console shows it (#800): the
 * provider, the nickname and the provider's own id (the SteamID64 a
 * game server forces a player in with), and when it was linked. The console
 * single sign-on identity has its own card and is not listed here.
 */
#[TypeScript]
final class UserLinkedAccountLineData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $provider,
        public readonly string $label,
        public readonly ?string $nickname,
        public readonly string $providerUserId,
        public readonly ?string $profileUrl,
        public readonly string $linkedAt,
    ) {}

    public static function ofIdentity(SocialIdentity $identity, string $label, ?string $profileUrl): self
    {
        return new self(
            (string) $identity->getKey(),
            $identity->provider,
            $label,
            $identity->nickname,
            $identity->provider_user_id,
            $profileUrl,
            $identity->linked_at->toIso8601String(),
        );
    }
}
