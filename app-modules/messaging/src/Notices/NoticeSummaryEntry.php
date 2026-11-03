<?php

declare(strict_types=1);

namespace Konventix\Messaging\Notices;

use Carbon\CarbonImmutable;

/**
 * One recorded notice as a daily summary sees it (D-NTF-07): the subject,
 * the payload it was raised with, and when.
 */
final readonly class NoticeSummaryEntry
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $noticeId,
        public string $subjectType,
        public string $subjectId,
        public string $dedupeKey,
        public array $payload,
        public CarbonImmutable $raisedAt,
    ) {}
}
