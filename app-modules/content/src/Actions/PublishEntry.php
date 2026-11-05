<?php

declare(strict_types=1);

namespace Konventix\Content\Actions;

use BackedEnum;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Konventix\Content\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Content\Enums\ContentType;
use Konventix\Content\Enums\Permission;
use Konventix\Content\Enums\PublicationState;
use Konventix\Content\Enums\Urgency;
use Konventix\Content\Events\AnnouncementPublished;
use Konventix\Content\Events\ContentEntryPublished;
use Konventix\Content\Events\EntryActionRecorded;
use Konventix\Content\Models\ContentEntry;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Publishes an entry, now or at a future moment.
 *
 * A future date produces `Scheduled`, not `Published` with a date ahead:
 * "is this live" should be answerable without arithmetic, and an entry
 * unpublished before its date must not silently appear when the date arrives.
 * `PublishScheduledEntries` promotes them when the time comes.
 *
 * An announcement emits **both** `ContentEntryPublished` and
 * `AnnouncementPublished` (D-CNT-08). It is still an entry, and a consumer
 * listing content should not have to understand notification semantics to see
 * it.
 *
 * Republishing is idempotent — an already-live entry is left alone rather
 * than re-emitting and re-notifying everyone.
 *
 * The moment is normalised to UTC here, where the transition is owned, not
 * at the caller: `content_entries.published_at` is a zone-less column and
 * Eloquent formats a Carbon in whatever zone the instance carries, so a
 * moment parsed as `+02:00` would be written down as its own digits and read
 * back two hours wrong (#246). Doing it in the console controller alone left
 * the next caller free to reintroduce that with nothing in the way.
 *
 * The events are built where the data is and dispatched through
 * `DB::afterCommit()`: `handle()` publishes inside a transaction, and a caller
 * that wraps it in its own and then fails must not have told Messaging about
 * an announcement that never went live. The audit entry (`content.entry-scheduled`
 * or `content.entry-published`, with the `notify` choice, #663) follows the same
 * commit, so a dry run, which rolls back, writes none. Outside a transaction — as
 * `PublishScheduledEntries` calls `announce()` — the dispatch runs at once.
 */
final class PublishEntry implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::PublishEntries;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    /**
     * `$notify` false publishes silently: no in-app notification and no mail
     * wave for an announcement (news never notifies anyway). Stored on the
     * entry, so a scheduled publication keeps the choice until it goes live.
     *
     * The default is the console's: an editor ticks "Notify" and can untick
     * it. The token API and MCP turn it round (#663): a call that does not say
     * `notify: true` passes false here, see `Api\EntryApiController`.
     */
    public function handle(ContentEntry $entry, ?CarbonInterface $at = null, bool $notify = true): ContentEntry
    {
        return DB::transaction(function () use ($entry, $at, $notify): ContentEntry {
            if ($entry->state === PublicationState::Published) {
                return $entry;
            }

            $moment = ($at ?? now())->utc();
            $isFuture = $moment->greaterThan(now());

            $entry->forceFill([
                'state' => $isFuture ? PublicationState::Scheduled : PublicationState::Published,
                'published_at' => $moment,
                'notify_on_publish' => $notify,
            ])->save();

            if ($isFuture) {
                // Nothing is announced until it is actually live.
                AfterCommit::dispatch(new EntryActionRecorded('content.entry-scheduled', $entry->getKey(), $entry->brand_id, null, [
                    'type' => $entry->type->value,
                    'slug' => $entry->slug,
                    'notify' => $notify,
                    'publishes_at' => $moment->toIso8601String(),
                ]));

                return $entry->refresh();
            }

            $this->announce($entry, $notify);

            return $entry->refresh();
        });
    }

    /**
     * @param  bool  $notify  false emits only the `ContentEntryPublished` fact
     *                        and skips `AnnouncementPublished`, which Messaging
     *                        turns into the in-app and mail wave
     *                        (`PublishScheduledEntries` for a stale backlog).
     */
    public function announce(ContentEntry $entry, bool $notify = true): void
    {
        $published = new ContentEntryPublished(
            entryId: $entry->id,
            brandId: $entry->brand_id,
            eventId: $entry->event_id,
            type: $entry->type->value,
            slug: $entry->slug,
            title: $entry->title,
            audience: $entry->audience->value,
            publishedAt: $entry->published_at->toIso8601String(),
        );

        DB::afterCommit(fn () => event($published));

        $announces = $notify && $entry->type === ContentType::Announcement;

        AfterCommit::dispatch(new EntryActionRecorded('content.entry-published', $entry->getKey(), $entry->brand_id, null, [
            'type' => $entry->type->value,
            'slug' => $entry->slug,
            'notify' => $entry->notify_on_publish,
            'announced' => $announces,
        ]));

        if (! $announces) {
            return;
        }

        $announced = new AnnouncementPublished(
            entryId: $entry->id,
            brandId: $entry->brand_id,
            eventId: $entry->event_id,
            slug: $entry->slug,
            title: $entry->title,
            // Intent only — Messaging maps it to channels and timing.
            urgency: ($entry->urgency ?? Urgency::Normal)->value,
            audience: $entry->audience->value,
            publishedAt: $entry->published_at->toIso8601String(),
            // The plain text `/news/{slug}` shows, only when the editor asked
            // for it to travel with the notification (#354).
            body: $entry->mailBody(),
            // Whom the notification is for, relative to `eventId` (#25, #102).
            notificationAudience: $entry->notification_audience->value,
        );

        DB::afterCommit(fn () => event($announced));
    }
}
