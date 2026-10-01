<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions;

use BackedEnum;
use Carbon\CarbonInterface;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Imports\ImportSummaryContributor;
use Konventix\Platform\Models\Brand;

/**
 * Only reads: it is an Action because it aggregates across modules and the
 * import-data capability guards it (spec §5.9).
 */
final class ReadImportSummary implements AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Permission::ImportData;
    }

    /**
     * @return array<string, array<string, int|string|array<string, int>>>
     */
    public function handle(Brand $brand, CarbonInterface $since): array
    {
        $summary = [];

        foreach (app()->tagged('konventix.import-summary') as $contributor) {
            /** @var ImportSummaryContributor $contributor */
            $summary[$contributor->key()] = $contributor->summarize((string) $brand->getKey(), $since);
        }

        ksort($summary);

        return $summary;
    }
}
