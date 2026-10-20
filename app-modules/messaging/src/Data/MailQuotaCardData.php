<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The operator zone's mail budgets (step-5 §6, R70): the operator-wide
 * shared budget once, with its brands named, and one budget per brand with
 * its own mail transport.
 */
#[TypeScript]
final class MailQuotaCardData extends Data
{
    /** @param list<MailQuotaBudgetData> $budgets */
    public function __construct(
        #[DataCollectionOf(MailQuotaBudgetData::class)]
        public readonly array $budgets,
    ) {}
}
