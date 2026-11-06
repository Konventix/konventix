<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Api;

use Konventix\Platform\Models\BrandStorageSetting;
use Spatie\LaravelData\Data;

/**
 * A brand's own object storage as the token API answers it (#741). The secret
 * access key is never in an answer: `hasSecretAccessKey` says only whether one
 * is set. The access key id is shown, as in the console.
 */
final class PlatformStorageSettingsData extends Data
{
    public function __construct(
        public readonly bool $useOwnStorage,
        public readonly ?string $bucket,
        public readonly ?string $region,
        public readonly ?string $endpoint,
        public readonly string $prefix,
        public readonly bool $usePathStyleEndpoint,
        public readonly bool $publicDirect,
        public readonly ?string $url,
        public readonly ?string $accessKeyId,
        public readonly bool $hasSecretAccessKey,
        public readonly int $itemsInOwnBucket,
    ) {}

    public static function ofSetting(?BrandStorageSetting $setting, int $itemsInOwnBucket): self
    {
        return new self(
            useOwnStorage: $setting !== null,
            bucket: $setting?->bucket,
            region: $setting?->region,
            endpoint: $setting?->endpoint,
            prefix: $setting->prefix ?? 'media',
            usePathStyleEndpoint: (bool) $setting?->use_path_style_endpoint,
            publicDirect: (bool) $setting?->public_direct,
            url: $setting?->url,
            accessKeyId: $setting?->credentials['key'] ?? null,
            hasSecretAccessKey: ($setting?->credentials['secret'] ?? null) !== null,
            itemsInOwnBucket: $itemsInOwnBucket,
        );
    }
}
