<?php

declare(strict_types=1);

namespace Konventix\Messaging\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Messaging\Inbox\InboxScope;
use Konventix\Messaging\Models\InboxNotification;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The signed-in person's own inbox on the host they are on (ADR-0041 point 6,
 * #315): the bell's feed, the inbox page, the unread and archived counts and
 * the row every inbox write is found through. A participant Query (spec D2):
 * `Capability::Authenticated`, and the row rule is the builder — only the
 * actor's own rows, through `InboxScope`, which stays the host-aware rule it
 * was (the brand's participant rows on a brand host, the operator's notices
 * on the admin host). Somebody else's row, or one this host does not serve,
 * is absent, and the controllers' `firstOrFail()` answers 404. An actor that
 * is not a person owns no inbox.
 *
 * Argument `[0]` selects the view: `INBOX` (default, archived rows left out),
 * `ARCHIVE`, or `ALL` (archived or not — what the archive endpoints address).
 *
 * @implements Query<InboxNotification>
 */
final class InboxQuery implements Query
{
    public const string INBOX = 'inbox';

    public const string ARCHIVE = 'archive';

    public const string ALL = 'all';

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        if ($actor->type !== ActorType::User) {
            return InboxNotification::query()->whereKey([]);
        }

        // Resolved here, not held: the scope reads request-scoped contexts
        // (`.ai/rules/listeners.md`).
        $inbox = app(InboxScope::class);

        return match ($arguments[0] ?? self::INBOX) {
            self::ARCHIVE => $inbox->archivedFor($actor->id),
            self::ALL => $inbox->including($actor->id),
            default => $inbox->for($actor->id),
        };
    }
}
