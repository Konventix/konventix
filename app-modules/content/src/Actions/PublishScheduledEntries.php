<?php

declare(strict_types=1);

namespace Konventix\Content\Actions;

use BackedEnum;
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
 * announcement notifies people when it goes live and not a week early.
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

        foreach ($due as $entry) {
            $entry->forceFill(['state' => PublicationState::Published])->save();
            $this->publishEntry->announce($entry->refresh());
            $promoted++;
        }

        return $promoted;
    }
}
