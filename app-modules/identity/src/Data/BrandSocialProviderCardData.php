<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Konventix\Identity\Enums\SocialAction;
use Konventix\Identity\Social\SocialProvider;
use Konventix\Identity\Social\SocialProviderSettings;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One provider on a brand's "Sign-in with Steam and Discord" card (#533):
 * the brand's three switches over the operator's, availability (credentials
 * are the operator's only), and the lock-out count for the confirmation.
 */
#[TypeScript]
final class BrandSocialProviderCardData extends Data
{
    /**
     * @param  array<int, SocialSwitchData>  $switches
     */
    public function __construct(
        public readonly string $provider,
        public readonly string $label,
        public readonly bool $available,
        /** @var array<int, SocialSwitchData> */
        #[DataCollectionOf(SocialSwitchData::class)]
        public readonly array $switches,
        public readonly int $providerOnlyAccounts,
    ) {}

    public static function ofProvider(SocialProvider $provider, SocialProviderSettings $settings, string $brandId, int $providerOnlyAccounts): self
    {
        $key = $provider->key();

        return new self(
            provider: $key,
            label: $provider->label(),
            available: $settings->available($key),
            switches: array_map(
                static fn (SocialAction $action): SocialSwitchData => SocialSwitchData::forBrand($settings, $key, $action, $brandId),
                SocialAction::cases(),
            ),
            providerOnlyAccounts: $providerOnlyAccounts,
        );
    }
}
