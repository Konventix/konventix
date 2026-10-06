<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Listeners;

use Illuminate\Support\Str;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Platform\Accounts\AccountMergeReport;

/**
 * #285 (spec B8, ruling CN8): a token the closed account issued keeps
 * `issued_by_user_id` (an actor column) and keeps working on behalf of the
 * `Merged` tombstone, whose roles moved to the survivor. Nothing moves;
 * every token still usable is listed in the merge report so the operator
 * reviews it (revoke, or issue a new one as the survivor). Ungated, inside
 * the merge transaction, writes nothing.
 *
 * Each line carries the token's name and the last six characters of its id as
 * the conflict's `detail`, so the operator knows which token to revoke.
 */
final class ReportApiTokensOnAccountsMerged
{
    private const string MODULE = 'extensibility';

    public function handle(AccountsMerged $event): void
    {
        $report = app(AccountMergeReport::class);
        $now = now();

        $tokens = ApiToken::query()
            ->where('issued_by_user_id', $event->mergedUserId)
            ->whereNull('revoked_at')
            ->get();

        foreach ($tokens as $token) {
            if ($token->isUsableAt($now)) {
                $report->conflict(self::MODULE, 'API token issued by the closed account', 'Still active, review', $token->name.' ('.Str::substr($token->getKey(), -6).')');
            }
        }
    }
}
