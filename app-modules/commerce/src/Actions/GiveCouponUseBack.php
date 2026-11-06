<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Commerce\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Commerce\Enums\CouponRedemptionState;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * "Give use back" (spec §7, §9): an organiser returns a use by hand — the
 * order stands, the person may use the code again. Two rows qualify: a spent
 * one, and a reserved one that NO order holds (a registration or waitlist
 * entry that may never end: a queue nobody is offered from, an approval
 * nobody decides). A reserved use WITH an order stays refused — releasing it
 * while the order can still be paid would let the use be spent twice; it
 * comes back with its order. A released one has nothing left to return.
 *
 * Audited with the reason, and the row stays with `released_by_user_id` —
 * the person behind the actor (an API token's acting user, ADR-0073).
 * Console and Token API share it (`ManageCoupons`, brand-scoped).
 */
final class GiveCouponUseBack implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

    public const string AUDIT_ACTION = 'commerce.coupon.use-given-back';

    public static function capability(): BackedEnum
    {
        return Permission::ManageCoupons;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    public function __construct(private readonly AuditRecorder $auditRecorder) {}

    /** Shared with the console list, so the button and the rule never drift. */
    public static function mayBeGivenBack(CouponRedemption $redemption): bool
    {
        return $redemption->state === CouponRedemptionState::Spent
            || ($redemption->state === CouponRedemptionState::Reserved && $redemption->order_id === null);
    }

    public function handle(CouponRedemption $redemption, string $reason): CouponRedemption
    {
        $actor = app(ActorContext::class)->current();
        $userId = match (true) {
            $actor === null, $actor->type === ActorType::System => null,
            $actor->type === ActorType::User => $actor->id,
            default => $actor->onBehalfOfUserId(),
        };

        $events = [];

        $released = DB::transaction(function () use ($redemption, $reason, $userId, &$events): CouponRedemption {
            $locked = CouponRedemption::withoutBrandScope()->whereKey($redemption->getKey())->lockForUpdate()->firstOrFail();

            if (! self::mayBeGivenBack($locked)) {
                throw ValidationException::withMessages(['reason' => __('Only a spent use, or a reserved use that no order holds, can be given back.')]);
            }

            $locked->forceFill([
                'state' => CouponRedemptionState::Released,
                'released_reason' => $reason,
                'released_by_user_id' => $userId,
                'released_at' => now(),
            ])->save();

            $events[] = ReleaseCouponRedemptions::releasedEvent($locked);

            return $locked;
        });

        ReleaseCouponRedemptions::dispatchAfterCommit($events);

        // After the record, never inside it (`AuditRecorder`'s docblock).
        $this->auditRecorder->record(
            action: self::AUDIT_ACTION,
            subjectId: (string) $released->getKey(),
            brandId: (string) $released->brand_id,
            context: [
                'reason' => $reason,
                'coupon_id' => (string) $released->coupon_id,
                'coupon_code_id' => (string) $released->coupon_code_id,
                'order_id' => $released->order_id === null ? null : (string) $released->order_id,
            ],
            // The token is its own actor (ADR-0073): only a person is passed as the user; for a token the
            // ambient actor names it, and `released_by_user_id` keeps the person who issued the token.
            actorUserId: $actor?->type === ActorType::User ? $userId : null,
        );

        return $released;
    }
}
