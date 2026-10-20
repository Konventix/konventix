<?php

declare(strict_types=1);

namespace Konventix\Messaging\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Enums\Permission;
use Konventix\Messaging\Models\MailBounce;
use Konventix\Messaging\Models\Suppression;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Concerns\NarrowsToConsoleScope;

/**
 * The Sperrliste (#562 A8): mail suppressions (D29 — nothing creates push or
 * in-app ones, and a row without an address is a ULID nobody can read) of
 * the console scope's brands, fail-closed. The one capability that adds and
 * lifts suppressions reads them too (D28). Every row carries
 * `bounce_message_id`, the delivery of the newest bounce linked to it (D32).
 * Escapes `BrandScope`; the lift re-finds its route-bound row through here.
 *
 * @implements Query<Suppression>
 */
final class SuppressionsQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ManageSuppressionList;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $brandIds = $this->brandsToRead($actor, []);

        $rows = Suppression::withoutBrandScope()
            ->select('messaging_suppressions.*')
            ->addSelect(['bounce_message_id' => MailBounce::withoutBrandScope()
                ->select('message_id')
                ->whereColumn('messaging_mail_bounces.suppression_id', 'messaging_suppressions.id')
                ->orderByDesc('received_at')
                ->limit(1)])
            ->where('messaging_suppressions.channel', Channel::Mail->value);

        return $brandIds === null ? $rows : $rows->whereIn('messaging_suppressions.brand_id', $brandIds);
    }
}
