<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Illuminate\Support\Collection;
use Konventix\Messaging\Models\BrandMailSettings;
use Konventix\Platform\Models\Brand;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One brand's line on the mail settings list: the sender it uses, whether it
 * has a transport of its own, and its sending quota overrides (null: the
 * deployment default).
 */
#[TypeScript]
final class MailSettingsBrandRowData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly ?string $fromName,
        public readonly ?string $fromAddress,
        public readonly ?string $timezone,
        public readonly bool $customTransport,
        public readonly ?int $mailQuotaPerHour,
        public readonly ?int $mailQuotaPerDay,
    ) {}

    /**
     * @param  iterable<Brand>  $brands
     * @param  Collection<string, BrandMailSettings>  $settings  keyed by brand id
     * @return list<array<string, mixed>>
     */
    public static function ofBrands(iterable $brands, Collection $settings): array
    {
        $rows = [];

        foreach ($brands as $brand) {
            $row = $settings->get((string) $brand->getKey());

            $rows[] = (new self(
                (string) $brand->getKey(),
                $brand->name,
                $row?->from_name,
                $row?->from_address,
                $row?->timezone,
                $row?->transport !== null,
                $row?->mail_quota_per_hour,
                $row?->mail_quota_per_day,
            ))->toArray();
        }

        return $rows;
    }
}
