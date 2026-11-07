<?php

declare(strict_types=1);

namespace Konventix\Compliance\Data;

use Konventix\Compliance\Models\Consent;
use Konventix\Platform\Data\Concerns\OfModels;
use Spatie\LaravelData\Data;

/**
 * Live agreements per policy version and capture context, as the consent
 * summary of the token API counts them.
 */
final class ComplianceConsentCountData extends Data
{
    use OfModels;

    public function __construct(
        public readonly string $policy,
        public readonly string $version,
        public readonly string $captureContext,
        public readonly int $count,
    ) {}

    /** `$row` is a `ConsentCountsQuery` row: it carries the counted `total`. */
    public static function ofModel(Consent $row): self
    {
        return new self(
            $row->policyVersion->policy->slug,
            $row->policyVersion->version,
            $row->capture_context,
            (int) $row->getAttribute('total'),
        );
    }
}
