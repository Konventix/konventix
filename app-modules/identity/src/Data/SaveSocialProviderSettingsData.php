<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Spatie\LaravelData\Attributes\Validation\BooleanType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One provider's card on the console's sign-in page (#533): the operator's
 * three switches (null = the configuration default) and the credential
 * fields, write-only — a blank field keeps what is stored, a `clear*` flag
 * removes it so the environment applies again (R7). Fields the provider does
 * not take are ignored by `SaveSocialProviderSettings`.
 */
#[TypeScript]
final class SaveSocialProviderSettingsData extends Data
{
    public function __construct(
        #[Nullable, BooleanType]
        public readonly ?bool $signup = null,
        #[Nullable, BooleanType]
        public readonly ?bool $login = null,
        #[Nullable, BooleanType]
        public readonly ?bool $link = null,
        #[Nullable, StringType, Max(255)]
        public readonly ?string $clientId = null,
        #[Nullable, StringType, Max(1024)]
        public readonly ?string $clientSecret = null,
        #[Nullable, StringType, Max(1024)]
        public readonly ?string $apiKey = null,
        #[BooleanType]
        public readonly bool $clearClientId = false,
        #[BooleanType]
        public readonly bool $clearClientSecret = false,
        #[BooleanType]
        public readonly bool $clearApiKey = false,
    ) {}

    public function credential(string $field): ?string
    {
        return match ($field) {
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'api_key' => $this->apiKey,
            default => null,
        };
    }

    public function clears(string $field): bool
    {
        return match ($field) {
            'client_id' => $this->clearClientId,
            'client_secret' => $this->clearClientSecret,
            'api_key' => $this->clearApiKey,
            default => false,
        };
    }
}
