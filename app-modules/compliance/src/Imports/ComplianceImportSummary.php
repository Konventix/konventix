<?php

declare(strict_types=1);

namespace Konventix\Compliance\Imports;

use Carbon\CarbonInterface;
use Konventix\Compliance\Models\Consent;
use Konventix\Compliance\Support\OutstandingConsentCounts;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Imports\ImportSummaryContributor;
use Konventix\Platform\Models\Brand;

final class ComplianceImportSummary implements ImportSummaryContributor
{
    public function key(): string
    {
        return 'consents';
    }

    /**
     * `granted` counts live consents, `grantedSince` those recorded since the
     * stop-check began, `outstanding` the member/version pairs still owing
     * agreement (what the gate would ask at first login).
     *
     * @return array{granted: int, grantedSince: int, outstanding: int}
     */
    public function summarize(string $brandId, CarbonInterface $since): array
    {
        $brand = Brand::query()->findOrFail($brandId);

        return app(BrandContext::class)->withBrand($brand, function () use ($brand, $since): array {
            $live = Consent::query()->whereNull('withdrawn_at');

            return [
                'granted' => (clone $live)->count(),
                'grantedSince' => (clone $live)->where('created_at', '>=', $since)->count(),
                'outstanding' => array_sum(array_column(app(OutstandingConsentCounts::class)->for($brand), 'count')),
            ];
        });
    }
}
