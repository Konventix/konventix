<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\Payment;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Query;

/**
 * The payments one provider's notifications may refer to, across every
 * brand: webhooks arrive on the stateless api surface where no brand is
 * resolved from the host (ADR-0010), so this is the one read that escapes
 * BrandScope. The row rule is "system only" — a person gets an empty
 * builder, so the operator-wide reach can never leak into a console.
 * Callers narrow it (`external_id`, `provider_transaction_id`, the key).
 *
 * @implements Query<Payment>
 */
final class WebhookPaymentsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewOrders;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        [$provider] = $arguments;

        $query = Payment::withoutBrandScope()->where('provider', $provider);

        return $actor->type === ActorType::System ? $query : $query->whereRaw('1 = 0');
    }
}
