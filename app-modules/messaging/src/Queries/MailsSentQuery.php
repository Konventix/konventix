<?php

declare(strict_types=1);

namespace Konventix\Messaging\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Enums\MessageStatus;
use Konventix\Messaging\Enums\Permission;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * The mail that left the transport, for the console dashboard's "Mails
 * versendet" card (#504): delivery-log rows on the mail channel with
 * status `sent` (a `sent_at` is written exactly then), for the brands in
 * argument `[0]` — never beyond the console scope, whatever a caller
 * passes. Whoever reads the message log may read how much was sent.
 *
 * Escapes `BrandScope`: the admin host resolves no brand (ADR-0029).
 *
 * @implements Query<MessageRecord>
 */
final class MailsSentQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewMessageLog;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];
        $scope = app(ConsoleScope::class);

        if ($scope->isResolved()) {
            $brandIds = array_values(array_filter($brandIds, fn (string $brandId): bool => $scope->allows($brandId)));
        }

        return MessageRecord::withoutBrandScope()
            ->whereIn('brand_id', $brandIds)
            ->where('channel', Channel::Mail)
            ->where('status', MessageStatus::Sent)
            ->whereNotNull('sent_at');
    }
}
