<?php

declare(strict_types=1);

namespace Konventix\Content\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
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
 */
final class PublishScheduledEntries implements AuthorizesRows, AuthorizingAction
{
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
            $this->publishEntry->announce($entry);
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
