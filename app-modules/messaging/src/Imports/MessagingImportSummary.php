<?php

declare(strict_types=1);

namespace Konventix\Messaging\Imports;

use Carbon\CarbonInterface;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Platform\Imports\ImportSummaryContributor;

final class MessagingImportSummary implements ImportSummaryContributor
{
    public function key(): string
    {
        return 'messages';
    }

    /**
     * @return array{queuedSince: int, suppressedImport: int}
     */
    public function summarize(string $brandId, CarbonInterface $since): array
    {
        $base = MessageRecord::withoutBrandScope()->where('brand_id', $brandId);

        return [
            'queuedSince' => (clone $base)->where('created_at', '>=', $since)->whereIn('status', ['queued', 'held', 'sent', 'bounced', 'withheld'])->count(),
            // Import rows carry backdated timestamps, so no time filter: every
            // message an import suppressed counts, whenever it was stamped.
            'suppressedImport' => (clone $base)->where('status_reason', 'suppressed_import')->count(),
        ];
    }
}
