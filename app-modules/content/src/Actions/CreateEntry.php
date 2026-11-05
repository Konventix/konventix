<?php

declare(strict_types=1);

namespace Konventix\Content\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Content\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Content\Actions\Concerns\GuardsNotificationAudience;
use Konventix\Content\Actions\Concerns\GuardsUniqueSlug;
use Konventix\Content\Data\ContentEntryData;
use Konventix\Content\Enums\ContentType;
use Konventix\Content\Enums\NotificationAudience;
use Konventix\Content\Enums\Permission;
use Konventix\Content\Enums\PublicationState;
use Konventix\Content\Events\EntryActionRecorded;
use Konventix\Content\Models\ContentEntry;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Creates an entry as a draft.
 *
 * Always a draft, whatever the caller wants: publishing emits events and
 * notifies people (`PublishEntry`), so it stays one deliberate act rather
 * than a side effect of pressing "create".
 *
 * Writes a `content.entry-created` audit entry after the commit, so a dry run
 * (a rolled-back transaction) records nothing (#663).
 *
 * `brand_id` is passed in and force-filled rather than taken from ambient
 * context, because the operator console creates entries for a brand it is not
 * currently resolved into (ADR-0029).
 */
final class CreateEntry implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;
    use GuardsNotificationAudience;
    use GuardsUniqueSlug;

    public static function capability(): BackedEnum
    {
        return Permission::ManageEntries;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnBrand($actor, (string) ($arguments[0] ?? ''));
    }

    public function handle(string $brandId, ContentEntryData $data, ?string $authorUserId = null): ContentEntry
    {
        return DB::transaction(function () use ($brandId, $data, $authorUserId): ContentEntry {
            $this->guardUniqueSlug($brandId, $data->slug);
            $this->guardNotificationAudience($data);

            $entry = new ContentEntry([
                'event_id' => $data->eventId,
                'author_user_id' => $authorUserId,
                'type' => $data->type,
                'slug' => $data->slug,
                'title' => $data->title,
                'teaser' => $data->teaser,
                'body' => $data->body,
                'state' => PublicationState::Draft,
                'audience' => $data->audience,
                // Announcement-only intent (D-CNT-08) — never stored on a
                // type that has no notification meaning.
                'urgency' => $data->type === ContentType::Announcement ? $data->urgency : null,
                'mail_full_text' => $data->type === ContentType::Announcement && $data->mailFullText,
                'notification_audience' => $data->type === ContentType::Announcement ? $data->notificationAudience : NotificationAudience::Members,
                'published_at' => null,
                'comments_enabled' => $data->commentsEnabled,
            ]);

            $entry->forceFill(['brand_id' => $brandId])->save();

            AfterCommit::dispatch(new EntryActionRecorded('content.entry-created', $entry->getKey(), $brandId, null, ['type' => $data->type->value, 'slug' => $data->slug]));

            return $entry;
        });
    }
}
