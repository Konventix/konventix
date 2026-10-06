<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Konventix\Platform\Accounts\AccountMergeReport;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A merge report as the console shows it (#285): for a preview
 * (`dryRun`) and after the merge. `email` names the closed account the
 * report is about, so the page can tell a stale preview from the address
 * now in the field.
 */
#[TypeScript]
final class AccountMergeReportData extends Data
{
    /**
     * @param  list<AccountMergeMoveData>  $moved
     * @param  list<AccountMergeConflictData>  $conflicts
     */
    public function __construct(
        public readonly string $email,
        public readonly bool $dryRun,
        #[DataCollectionOf(AccountMergeMoveData::class)]
        public readonly array $moved,
        #[DataCollectionOf(AccountMergeConflictData::class)]
        public readonly array $conflicts,
    ) {}

    public static function ofReport(string $email, AccountMergeReport $report): self
    {
        $lines = $report->toArray();

        return new self(
            email: $email,
            dryRun: $report->isDryRun(),
            moved: array_map(fn (array $line): AccountMergeMoveData => new AccountMergeMoveData(...$line), $lines['moved']),
            conflicts: array_map(fn (array $line): AccountMergeConflictData => new AccountMergeConflictData(...$line), $lines['conflicts']),
        );
    }
}
