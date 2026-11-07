<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Konventix\Platform\Models\BrandStorageSetting;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A brand's own-storage settings as the edit form opens with them. The secret
 * key itself never travels back to the browser: only whether one is stored.
 */
#[TypeScript]
final class StorageSettingsViewData extends Data
{
    public function __construct(
        public readonly bool $useOwnStorage,
        public readonly ?string $bucket,
        public readonly ?string $region,
        public readonly ?string $endpoint,
        public readonly ?string $prefix,
        public readonly bool $usePathStyleEndpoint,
        public readonly bool $publicDirect,
        public readonly ?string $url,
        public readonly ?string $accessKeyId,
        public readonly bool $hasSecretAccessKey,
    ) {}

    public static function ofSetting(?BrandStorageSetting $settings): self
    {
        return new self(
            $settings !== null,
            $settings?->bucket,
            $settings?->region,
            $settings?->endpoint,
            $settings->prefix ?? 'media',
            (bool) $settings?->use_path_style_endpoint,
            (bool) $settings?->public_direct,
            $settings?->url,
            $settings?->credentials['key'] ?? null,
            ($settings?->credentials['secret'] ?? null) !== null,
        );
    }
}
