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
 * Takes an entry back out of public view.
 *
 * Works on a `Scheduled` entry too, and that is the point of keeping
 * `Scheduled` a distinct state: unpublishing something before its date has to
 * actually stop it appearing, which a "published with a future date" model
 * could not guarantee without also clearing the date.
 *
 * `published_at` is deliberately kept: it is the record of when this was last
 * live, and republishing should not pretend it never was.
 */
final class UnpublishEntry implements AuthorizesRows, AuthorizingAction, DryRunSafe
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
            if (! in_array($entry->state, [PublicationState::Published, PublicationState::Scheduled], true)) {
                return $entry;
            }

            $entry->forceFill(['state' => PublicationState::Unpublished])->save();

            AfterCommit::dispatch(new EntryActionRecorded('content.entry-unpublished', $entry->getKey(), $entry->brand_id, null, ['type' => $entry->type->value, 'slug' => $entry->slug]));

            return $entry->refresh();
        });
    }
}
