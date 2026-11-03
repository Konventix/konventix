<?php

declare(strict_types=1);

namespace Konventix\Messaging\Contracts;

use Konventix\Messaging\Notices\NoticeSummaryInput;
use Spatie\LaravelData\Data;

/**
 * The per-type builder of a daily summary (D-NTF-07, D-NTF-08): the module
 * that owns the notice type decides what its summary says (ADR-0048 point 3).
 * Named on the type (`NoticeType::$summary`); Messaging collects the entries,
 * picks the recipients (stage 1 of the type's chain), and sends at 08:00 in
 * the brand's zone.
 *
 * `payload()` answers null when there is nothing worth reporting; the entries
 * are then marked summarised and nothing is sent.
 */
interface NoticeSummary
{
    public function templateKey(): string;

    public function payload(NoticeSummaryInput $input): ?Data;
}
