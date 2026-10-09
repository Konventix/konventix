<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The signed-in person's own personal coupon codes on this brand (#440,
 * coupons spec D-CPN-07/08) — `MyOrdersQuery`'s rule for codes: a
 * participant operation, `Capability::Authenticated`, and the row rule is
 * the builder — only codes whose `owner_user_id` is the actor. A shared code
 * has no owner and is never here; another brand's code is absent through the
 * ordinary brand scope (ADR-0010). An actor that is not a person owns none.
 *
 * @implements Query<CouponCode>
 */
final class MyCouponCodesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        if ($actor->type !== ActorType::User) {
            return CouponCode::query()->whereKey([]);
        }

        return CouponCode::query()->where('owner_user_id', $actor->id);
    }
}
