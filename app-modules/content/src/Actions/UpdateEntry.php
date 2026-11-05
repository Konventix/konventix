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
use Konventix\Content\Events\EntryActionRecorded;
use Konventix\Content\Models\ContentEntry;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Edits an entry's content.
 *
 * Touches neither `state` nor `published_at`: an editor fixing a typo in a
 * live article must not accidentally republish it, and re-emitting
 * `ContentEntryPublished` on every save would notify people twice for one
 * announcement. Moving an entry through its lifecycle is `PublishEntry`,
 * `UnpublishEntry` and `ArchiveEntry`.
 *
 * No revision is written — D-CNT-09 settled that there is no revision table
 * at release; the audit trail records who changed what (`content.entry-updated`,
 * written after the commit; type and slug only, never the text, #663).
 */
final class UpdateEntry implements AuthorizesRows, AuthorizingAction, DryRunSafe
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
        return $this->mayActOnRows($actor, $arguments);
    }

    public function handle(ContentEntry $entry, ContentEntryData $data): ContentEntry
    {
        return DB::transaction(function () use ($entry, $data): ContentEntry {
            $this->guardUniqueSlug($entry->brand_id, $data->slug, $entry->getKey());
            $this->guardNotificationAudience($data);

            $entry->forceFill([
                'event_id' => $data->eventId,
                'type' => $data->type,
                'slug' => $data->slug,
                'title' => $data->title,
                'teaser' => $data->teaser,
                'body' => $data->body,
                'audience' => $data->audience,
                'urgency' => $data->type === ContentType::Announcement ? $data->urgency : null,
                'mail_full_text' => $data->type === ContentType::Announcement && $data->mailFullText,
                'notification_audience' => $data->type === ContentType::Announcement ? $data->notificationAudience : NotificationAudience::Members,
                'comments_enabled' => $data->commentsEnabled,
            ])->save();

            AfterCommit::dispatch(new EntryActionRecorded('content.entry-updated', $entry->getKey(), $entry->brand_id, null, ['type' => $data->type->value, 'slug' => $data->slug]));

            return $entry->refresh();
        });
    }
}
