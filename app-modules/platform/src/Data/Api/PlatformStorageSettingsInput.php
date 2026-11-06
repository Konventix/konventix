<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Api;

use Closure;
use Konventix\Platform\Data\BrandStorageSettingsData;
use Spatie\LaravelData\Data;

/**
 * The body that sets or clears a brand's own storage through the token API
 * (#741): the console form's fields and rules (`BrandStorageSettingsData`),
 * plus one: an endpoint or public URL may not carry credentials
 * (`https://key:secret@host`), which would put a secret into a field every
 * answer, log and audit entry shows. The secret goes in `secretAccessKey` and
 * nowhere else; a null one keeps the stored one.
 */
final class PlatformStorageSettingsInput extends Data
{
    public function __construct(
        public readonly bool $useOwnStorage = false,
        public readonly ?string $bucket = null,
        public readonly ?string $region = null,
        public readonly ?string $endpoint = null,
        public readonly ?string $prefix = null,
        public readonly bool $usePathStyleEndpoint = false,
        public readonly bool $publicDirect = false,
        public readonly ?string $url = null,
        public readonly ?string $accessKeyId = null,
        public readonly ?string $secretAccessKey = null,
    ) {}

    /** @return array<string, array<int, mixed>> */
    public static function rules(): array
    {
        $noCredentials = function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && (parse_url($value, PHP_URL_USER) !== null || parse_url($value, PHP_URL_PASS) !== null)) {
                $fail(__('This address may not contain a user name or password.'));
            }
        };

        $rules = BrandStorageSettingsData::rules();
        $rules['endpoint'][] = $noCredentials;
        $rules['url'][] = $noCredentials;

        return $rules;
    }

    public function toSettings(): BrandStorageSettingsData
    {
        return new BrandStorageSettingsData(
            useOwnStorage: $this->useOwnStorage,
            bucket: $this->bucket,
            region: $this->region,
            endpoint: $this->endpoint,
            prefix: $this->prefix,
            usePathStyleEndpoint: $this->usePathStyleEndpoint,
            publicDirect: $this->publicDirect,
            url: $this->url,
            accessKeyId: $this->accessKeyId,
            secretAccessKey: $this->secretAccessKey,
        );
    }
}
