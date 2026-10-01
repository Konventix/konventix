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
     * @return array{queuedSince: int, suppressedImportSince: int}
     */
    public function summarize(string $brandId, CarbonInterface $since): array
    {
        $base = MessageRecord::withoutBrandScope()->where('brand_id', $brandId)->where('created_at', '>=', $since);

        return [
            'queuedSince' => (clone $base)->whereIn('status', ['queued', 'held', 'sent'])->count(),
            'suppressedImportSince' => (clone $base)->where('status_reason', 'suppressed_import')->count(),
        ];
    }
}
