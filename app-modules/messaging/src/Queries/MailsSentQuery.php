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
use Konventix\Platform\Concerns\NarrowsToConsoleScope;

/**
 * The mail that left the transport, for the console dashboard's "Mails
 * versendet" card (#504): delivery-log rows on the mail channel with
 * status `sent` or `bounced` (#562 D30; a `sent_at` is written exactly then), for the brands in
 * argument `[0]` — never beyond the console scope, whatever a caller
 * passes (fail-closed: a person whose scope is not resolved reads nothing). Whoever reads the message log may read how much was sent.
 *
 * Escapes `BrandScope`: the admin host resolves no brand (ADR-0029).
 *
 * @implements Query<MessageRecord>
 */
final class MailsSentQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ViewMessageLog;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];
        $brandIds = $this->withinScope($actor, $brandIds);

        return MessageRecord::withoutBrandScope()
            ->whereIn('brand_id', $brandIds)
            ->where('channel', Channel::Mail)
            // #562 D30: a bounced mail left the transport; it stays counted.
            ->whereIn('status', [MessageStatus::Sent->value, MessageStatus::Bounced->value])
            ->whereNotNull('sent_at');
    }
}
