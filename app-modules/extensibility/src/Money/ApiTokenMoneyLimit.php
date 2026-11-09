<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Money;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Extensibility\Data\ApiTokenMoneyMovementData;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Extensibility\Models\ApiTokenMoneyMovement;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Data\MoneyLimitStatusData;
use Konventix\Platform\DryRun\DryRunContext;
use Konventix\Platform\Money\MoneyLimit;
use Konventix\Platform\Money\MoneyLimitExceeded;
use Konventix\Platform\Money\MoneyMovement;
use Konventix\Platform\Money\MoneyMovementUnclear;
use Konventix\Platform\Money\MoneyReservation;
use Konventix\Platform\Money\NoMoneyReservation;

/**
 * The per-token money limit (#743, operator decision: tokens may move money,
 * each with its own limit, **default 0**).
 *
 * **The window is the last 24 hours, rolling.** A lifetime total ages badly: a
 * token that has done its job for a year would one day be stuck with no way
 * to tell a limit that was spent from one that was set too low. A calendar
 * day needs a timezone and has a midnight cliff (a full limit at 23:59 and
 * again at 00:01). A rolling day needs neither, and "used in the last 24 h"
 * is what the console shows next to the limit.
 *
 * **What counts:** every ledger row that is not `released`, created within the
 * window. A `reserved` row counts because its provider call may have moved
 * the money; only a definite provider refusal gives the room back.
 *
 * **Why the lock:** the check and the insert run in one transaction that holds
 * `SELECT ... FOR UPDATE` on the token's row, so two refunds racing for the
 * last of the limit are serialised: the second reads the first's reservation
 * and is refused. The lock is held for the check only, never across the
 * provider call.
 *
 * **Why the subject check:** the key is a hash of how a refund is written, so
 * the same refund written differently (or a whole-order refund beside a line
 * refund) finds no row of its own. A movement that doesn't stand alone is also
 * refused while the same token holds another unresolved `reserved` row on the
 * same subject in the window (#744); a person looks at the order first.
 *
 * **Why the key:** the ledger is unique per (token, key). A retry of the same
 * movement finds its row and is refused, because the first may have paid: a row
 * still `reserved` has an unknown outcome, and a `confirmed` one that reaches
 * this point was paid but not recorded (a recorded one stops at the caller's
 * replay guard). Only a row the provider definitely refused (released) is taken
 * up again by the retry, and checked again.
 */
final class ApiTokenMoneyLimit implements MoneyLimit
{
    public const int WINDOW_HOURS = 24;

    /**
     * How long a `reserved` row must have waited before a person may settle it (#749): a provider call still running
     * is `reserved` too, and settling it "not paid" while it completes would free the room for a second payment.
     * The PSP clients give up well inside this.
     */
    public const int SETTLE_AFTER_MINUTES = 5;

    public const string AUDIT_EXCEEDED = 'extensibility.api-token.money-limit-exceeded';

    public const string AUDIT_UNCLEAR = 'extensibility.api-token.money-movement-refused';

    public function __construct(
        private readonly DryRunContext $dryRun,
        private readonly AuditRecorder $audit,
    ) {}

    /**
     * Cents the tokens used in the window, keyed by token id.
     *
     * @param  array<int, string>  $tokenIds
     * @return array<string, int>
     */
    public static function usedInWindow(array $tokenIds): array
    {
        if ($tokenIds === []) {
            return [];
        }

        $rows = ApiTokenMoneyMovement::query()
            ->whereIn('api_token_id', $tokenIds)
            ->where('status', '!=', ApiTokenMoneyMovement::RELEASED)
            ->where('created_at', '>=', self::windowStart())
            ->groupBy('api_token_id')
            ->selectRaw('api_token_id, sum(amount_cents) as used')
            ->pluck('used', 'api_token_id');

        return array_map(intval(...), $rows->all());
    }

    /**
     * The movements of a token a person has to settle (#749): `reserved` rows
     * inside the window and waiting at least `SETTLE_AFTER_MINUTES`, oldest first. They hold room and block a repeat.
     *
     * @return list<ApiTokenMoneyMovementData>
     */
    public static function unclearInWindow(string $tokenId): array
    {
        $rows = ApiTokenMoneyMovement::query()
            ->where('api_token_id', $tokenId)
            ->where('status', ApiTokenMoneyMovement::RESERVED)
            ->where('created_at', '>=', self::windowStart())
            ->where('created_at', '<=', CarbonImmutable::now()->subMinutes(self::SETTLE_AFTER_MINUTES))
            ->orderBy('created_at')
            ->get()
            ->map(ApiTokenMoneyMovementData::ofModel(...))
            ->all();

        return array_values($rows);
    }

    public function reserve(MoneyMovement $movement): MoneyReservation
    {
        if ($movement->actor->type !== ActorType::ApiToken) {
            return new NoMoneyReservation(MoneyLimitStatusData::unlimited($movement->cents));
        }

        // A dry run answers the same question and writes nothing: no lock,
        // no ledger row, no audit entry for a denial that did not happen.
        if ($this->dryRun->active()) {
            $token = ApiToken::query()->find($movement->actor->id);
            $existing = $token === null ? null : $this->existing($token->getKey(), $movement);
            $held = $existing !== null && $existing->status !== ApiTokenMoneyMovement::RELEASED;

            if ($held || ($token !== null && ! $movement->standsAlone && $this->otherUnresolvedOnSubject((string) $token->getKey(), $movement))) {
                throw new MoneyMovementUnclear;
            }

            $status = $this->status($token, $movement, $held);

            if (! $status->allowed) {
                throw new MoneyLimitExceeded($status);
            }

            return new NoMoneyReservation($status);
        }

        [$row, $status, $token, $unclear] = DB::transaction(function () use ($movement): array {
            $token = ApiToken::query()->whereKey($movement->actor->id)->lockForUpdate()->first();

            if ($token === null) {
                return [null, $this->status(null, $movement, false), null, false];
            }

            $existing = $this->existing((string) $token->getKey(), $movement);
            $counted = $existing !== null && $existing->status !== ApiTokenMoneyMovement::RELEASED;
            $status = $this->status($token, $movement, $counted);

            // The same key again, not released: in flight, unclear, or paid but not recorded. It must not ask the
            // provider again (two identical refunds would move twice, one charge).
            if ($counted) {
                return [null, $status, $token, true];
            }

            // The same money asked for in another form (lines in another order, a whole-order refund beside a line
            // refund) has another key but is still the same order: while this token's earlier movement on the subject
            // is unresolved, a movement that may not come twice waits for a person. Under the token lock, so two
            // forms racing cannot both read an empty ledger.
            if (! $movement->standsAlone && $this->otherUnresolvedOnSubject((string) $token->getKey(), $movement)) {
                return [null, $status, $token, true];
            }

            if (! $status->allowed) {
                return [null, $status, $token, false];
            }

            $attributes = [
                'action' => $movement->action,
                'subject_kind' => $movement->subjectType,
                'subject_ref' => $movement->subjectId,
                'brand_id' => $movement->brandId,
                'amount_cents' => $movement->cents,
                'currency' => $movement->currency,
                'status' => ApiTokenMoneyMovement::RESERVED,
                'released_at' => null,
                'confirmed_at' => null,
            ];

            if ($existing !== null) {
                // Released earlier: this retry takes the room up again, now.
                $existing->forceFill($attributes + ['created_at' => now()])->save();

                return [$existing, $status, $token, false];
            }

            $row = new ApiTokenMoneyMovement($attributes);
            $row->forceFill(['api_token_id' => $token->getKey(), 'movement_key' => $movement->key])->save();

            return [$row, $status, $token, false];
        });

        if ($unclear) {
            $this->auditDenial($movement, $status, $token, self::AUDIT_UNCLEAR);

            throw new MoneyMovementUnclear;
        }

        if ($row === null) {
            $this->auditDenial($movement, $status, $token, self::AUDIT_EXCEEDED);

            throw new MoneyLimitExceeded($status);
        }

        return new TokenMoneyReservation((string) $row->getKey(), $status);
    }

    /**
     * @param  bool  $counted  The movement already holds its room in the ledger: it is not asked for twice.
     */
    private function status(?ApiToken $token, MoneyMovement $movement, bool $counted): MoneyLimitStatusData
    {
        $limit = $token === null ? 0 : (int) $token->money_limit_cents;
        $used = $token === null ? 0 : (self::usedInWindow([(string) $token->getKey()])[(string) $token->getKey()] ?? 0);
        $after = $counted ? $used : $used + $movement->cents;

        return new MoneyLimitStatusData(
            limited: true,
            allowed: $after <= $limit,
            limitCents: $limit,
            usedCents: $used,
            requestedCents: $movement->cents,
            remainingCents: $limit > $used ? $limit - $used : 0,
            windowHours: self::WINDOW_HOURS,
        );
    }

    /**
     * Another `reserved` row of this token on the same subject inside the window: a movement whose provider call is
     * still running or whose outcome is unknown (a `confirmed` one is settled, a `released` one gave the room back).
     */
    private function otherUnresolvedOnSubject(string $tokenId, MoneyMovement $movement): bool
    {
        return ApiTokenMoneyMovement::query()
            ->where('api_token_id', $tokenId)
            ->where('subject_kind', $movement->subjectType)
            ->where('subject_ref', $movement->subjectId)
            ->where('status', ApiTokenMoneyMovement::RESERVED)
            ->where('movement_key', '!=', $movement->key)
            ->where('created_at', '>=', self::windowStart())
            ->exists();
    }

    private function existing(string $tokenId, MoneyMovement $movement): ?ApiTokenMoneyMovement
    {
        return ApiTokenMoneyMovement::query()
            ->where('api_token_id', $tokenId)
            ->where('movement_key', $movement->key)
            ->first();
    }

    /**
     * After the transaction, so a denied attempt is on record whatever the
     * caller does with the exception (a rolled-back outer transaction would
     * take an earlier write with it only if one were open, which the Actions
     * calling this do not hold).
     */
    private function auditDenial(MoneyMovement $movement, MoneyLimitStatusData $status, ?ApiToken $token, string $action): void
    {
        $this->audit->record(
            action: $action,
            subjectId: $movement->actor->id,
            brandId: $movement->brandId,
            context: [
                'movement' => $movement->action,
                'subject_kind' => $movement->subjectType,
                'subject_ref' => $movement->subjectId,
                'amount_cents' => $movement->cents,
                'currency' => $movement->currency,
                'limit_cents' => $status->limitCents,
                'used_cents' => $status->usedCents,
                'remaining_cents' => $status->remainingCents,
                'window_hours' => self::WINDOW_HOURS,
            ],
            actorType: ActorType::ApiToken->value,
            actorId: $movement->actor->id,
            onBehalfOfUserId: $token?->issued_by_user_id,
        );
    }

    private static function windowStart(): CarbonImmutable
    {
        return CarbonImmutable::now()->subHours(self::WINDOW_HOURS);
    }
}
