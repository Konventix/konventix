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
 * One provider's card on the Sign-in providers page (#533): availability
 * and what is missing for it, the write-only credential fields with their
 * source, the three switches, how many accounts have no other way in, and
 * the callback URLs to register at the provider. Never a credential value
 * (R7).
 */
#[TypeScript]
final class SocialProviderSettingsCardData extends Data
{
    /**
     * @param  array<int, string>  $missingCredentials
     * @param  array<int, CredentialFieldData>  $credentials
     * @param  array<int, SocialSwitchData>  $switches
     * @param  array<int, string>  $callbackUrls
     */
    public function __construct(
        public readonly string $provider,
        public readonly string $label,
        public readonly bool $available,
        /** @var array<int, string> */
        public readonly array $missingCredentials,
        /** @var array<int, CredentialFieldData> */
        #[DataCollectionOf(CredentialFieldData::class)]
        public readonly array $credentials,
        /** @var array<int, SocialSwitchData> */
        #[DataCollectionOf(SocialSwitchData::class)]
        public readonly array $switches,
        public readonly int $providerOnlyAccounts,
        /** @var array<int, string> */
        public readonly array $callbackUrls,
        public readonly ?int $callbackUrlLimit,
    ) {}

    /**
     * @param  list<string>  $callbackUrls
     */
    public static function ofProvider(SocialProvider $provider, SocialProviderSettings $settings, int $providerOnlyAccounts, array $callbackUrls): self
    {
        $key = $provider->key();

        return new self(
            provider: $key,
            label: $provider->label(),
            available: $settings->available($key),
            missingCredentials: $settings->missingCredentials($key),
            credentials: array_map(
                static fn (string $field): CredentialFieldData => new CredentialFieldData(
                    field: $field,
                    secret: $field !== 'client_id',
                    source: $settings->source($key, $field),
                ),
                array_keys($provider->credentialConfigKeys()),
            ),
            switches: array_map(
                static fn (SocialAction $action): SocialSwitchData => SocialSwitchData::forOperator($settings, $key, $action),
                SocialAction::cases(),
            ),
            providerOnlyAccounts: $providerOnlyAccounts,
            callbackUrls: $callbackUrls,
            callbackUrlLimit: $provider->callbackUrlLimit(),
        );
    }
}
