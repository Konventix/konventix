<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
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
use LogicException;

/**
 * "Give use back" (spec §7, §9): an organiser returns a spent use by hand —
 * the order stands, the person may use the code again. Spent only: a reserved
 * use comes back on its own when its order or registration does not go
 * through, and a released one has nothing left to return.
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

            if ($locked->state !== CouponRedemptionState::Spent) {
                throw new LogicException("Coupon use [{$locked->getKey()}] is {$locked->state->value}; only a spent use can be given back.");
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
            actorUserId: $userId,
        );

        return $released;
    }
}
