<?php

declare(strict_types=1);

namespace Konventix\Messaging\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Messaging\Enums\Permission;
use Konventix\Messaging\Models\MailBounce;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Concerns\NarrowsToConsoleScope;

/**
 * Bounce rows (#562 D17): part of the delivery log, so they carry recipient
 * addresses and read under `messaging.view-message-log`, never under the
 * mail-settings capability. Argument `[0]` narrows to brand ids (empty: the
 * whole console scope), always within the scope, fail-closed. Each row
 * carries the state of the suppression it links (`suppression_found`,
 * `suppression_lifted_at`), read by a join — a join applies no scope.
 *
 * @implements Query<MailBounce>
 */
final class MailBouncesQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ViewMessageLog;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $requested = is_array($arguments[0] ?? null) ? array_values(array_map('strval', $arguments[0])) : [];
        $brandIds = $this->brandsToRead($actor, $requested);

        $rows = MailBounce::withoutBrandScope()
            ->leftJoin('messaging_suppressions as bounce_suppression', 'bounce_suppression.id', '=', 'messaging_mail_bounces.suppression_id')
            ->select('messaging_mail_bounces.*', 'bounce_suppression.id as suppression_found', 'bounce_suppression.lifted_at as suppression_lifted_at');

        return $brandIds === null ? $rows : $rows->whereIn('messaging_mail_bounces.brand_id', $brandIds);
    }
}
