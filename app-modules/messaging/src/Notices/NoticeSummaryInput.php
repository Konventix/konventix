<?php

declare(strict_types=1);

namespace Konventix\Messaging\Notices;

use Carbon\CarbonImmutable;

/**
 * What a `NoticeSummary` builds one brand's daily summary from (D-NTF-07):
 * the type, the brand (null for subjects without one), the brand's zone,
 * the window it covers (`until` is 08:00 local today), and the entries
 * recorded in it, oldest first.
 */
final readonly class NoticeSummaryInput
{
    /**
     * @param  list<NoticeSummaryEntry>  $entries
     */
    public function __construct(
        public string $typeKey,
        public string $operatorId,
        public ?string $brandId,
        public string $timezone,
        public CarbonImmutable $until,
        public array $entries,
    ) {}
}
