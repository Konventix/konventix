<?php

declare(strict_types=1);

namespace Konventix\Content\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Content\Actions\Concerns\ChecksConsoleBrand;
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
 * Retires an entry for good.
 *
 * Archived is where entries go to stop cluttering the editor's list, so it is
 * reachable from any state — including a live one, which it takes off the
 * site on the way, since `Live` asks for `Published`.
 *
 * Deliberately not a delete: an archived entry keeps its slug reserved and
 * its comments attached, and a deletion is a Compliance concern with its own
 * machinery (retention, tombstones), not an editor button.
 */
final class ArchiveEntry implements AuthorizesRows, AuthorizingAction, DryRunSafe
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

    public function handle(ContentEntry $entry): ContentEntry
    {
        return DB::transaction(function () use ($entry): ContentEntry {
            if ($entry->state === PublicationState::Archived) {
                return $entry;
            }

            $entry->forceFill(['state' => PublicationState::Archived])->save();

            AfterCommit::dispatch(new EntryActionRecorded('content.entry-archived', $entry->getKey(), $entry->brand_id, null, ['type' => $entry->type->value, 'slug' => $entry->slug]));

            return $entry->refresh();
        });
    }
}
