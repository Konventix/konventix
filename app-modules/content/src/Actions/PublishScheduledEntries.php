<?php

declare(strict_types=1);

namespace Konventix\Content\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Konventix\Content\Enums\Permission;
use Konventix\Content\Enums\PublicationState;
use Konventix\Content\Models\ContentEntry;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Promotes scheduled entries whose moment has arrived.
 *
 * Only `Scheduled` ones: an entry unpublished before its date stays
 * unpublished, which is the whole reason `Scheduled` is its own state rather
 * than a published row with a future timestamp.
 *
 * Announcing happens here rather than at scheduling time, so a scheduled
 * announcement notifies people when it goes live and not a week early. Each
 * row is promoted in its own transaction under a row lock with the state
 * re-checked, and announced once that transaction has committed.
 *
 * An entry is only announced (in-app and mail wave) while its moment is at
 * most `ANNOUNCE_WINDOW_MINUTES` ago. An older one is still published, since
 * the operator scheduled it, but silently: the sweep was scheduled nowhere
 * before 0.21.0, and its first run (or the first after an outage) must not
 * send a notification wave for a backlog of stale news. The silent path still
 * emits the `ContentEntryPublished` fact, which has no notification meaning,
 * and writes one info line per entry (id only, no content).
 */
final class PublishScheduledEntries implements AuthorizesRows, AuthorizingAction
{
    /**
     * How long after its moment a scheduled entry may still be announced.
     * Generous against the one-minute schedule, tight against a backlog.
     */
    public const int ANNOUNCE_WINDOW_MINUTES = 15;

    public static function capability(): BackedEnum
    {
        return Permission::PublishEntries;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $actor->type === ActorType::System;
    }

    public function __construct(
        private readonly PublishEntry $publishEntry,
    ) {}

    /**
     * @return int number of entries promoted
     */
    public function handle(): int
    {
        $promoted = 0;

        $due = ContentEntry::withoutBrandScope()
            ->where('state', PublicationState::Scheduled)
            ->whereNotNull('published_at')
            ->where('published_at', '<=', now())
            ->cursor();

        foreach ($due as $candidate) {
            $entry = $this->promote((string) $candidate->getKey());

            if ($entry === null) {
                continue;
            }

            // After the commit, and only for a row this run really promoted.
            // Past the window the row is live but nobody is told.
            $stale = $entry->published_at->lessThan(now()->subMinutes(self::ANNOUNCE_WINDOW_MINUTES));

            if ($stale) {
                Log::info('Scheduled entry published without announcement: its moment is past the announce window.', [
                    'entry_id' => $entry->getKey(),
                    'scheduled_for' => $entry->published_at->toIso8601String(),
                ]);
            }

            $this->publishEntry->announce($entry, notify: ! $stale && $entry->notify_on_publish);
            $promoted++;
        }

        return $promoted;
    }

    /**
     * Promotes one row under a lock, after re-reading it: between the select
     * above and here an editor may have published, unpublished or archived
     * the entry by hand, and promoting the stale copy would announce a row
     * that is already live (or no longer scheduled) a second time.
     */
    private function promote(string $id): ?ContentEntry
    {
        return DB::transaction(function () use ($id): ?ContentEntry {
            $entry = ContentEntry::withoutBrandScope()->whereKey($id)->lockForUpdate()->first();

            if ($entry === null
                || $entry->state !== PublicationState::Scheduled
                || $entry->published_at === null
                || $entry->published_at->greaterThan(now())) {
                return null;
            }

            $entry->forceFill(['state' => PublicationState::Published])->save();

            return $entry->refresh();
        });
    }
}
