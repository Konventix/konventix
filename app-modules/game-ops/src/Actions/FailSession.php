<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Actions\Concerns\LocksSessions;
use Konventix\GameOps\Enums\FailureReason;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Events\MatchSessionFailed;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Sessions\SessionTransitions;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Hands a session to the desk with a reason (spec §6, D-GOP-13). Never
 * releases a server: a held lease waits for the desk (retry, manual server,
 * configure anyway) or for the reclaim rule. A session that is already
 * failed or terminal stays as it is: the first reason is the desk's lead.
 * `detail` is operator-facing and never carries a secret.
 */
final class FailSession implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesBrandRows, LocksSessions;

    public static function capability(): BackedEnum
    {
        return Permission::OperateSessions;
    }

    public function handle(MatchSession $session, FailureReason $reason, ?string $detail = null): void
    {
        DB::transaction(function () use ($session, $reason, $detail): void {
            $session = $this->lockSession($session);

            if ($session->state->isTerminal() || $session->state === MatchSessionState::Failed) {
                return;
            }

            SessionTransitions::move($session, MatchSessionState::Failed);

            $failedAt = CarbonImmutable::now();
            $session->forceFill([
                'failure_reason' => $reason,
                'failure_detail' => $detail === null ? null : Str::limit($detail, 250),
                'failed_at' => $failedAt,
                'unhealthy_since' => null,
            ])->save();

            AfterCommit::dispatch(new MatchSessionFailed(
                matchSessionId: $session->id,
                competitionMatchId: $session->competition_match_id,
                brandId: $session->brand_id,
                reason: $reason->value,
                failedAt: $failedAt->toIso8601String(),
            ));
        });
    }
}
