<?php

declare(strict_types=1);

namespace Konventix\Content\Interactions;

use Illuminate\Contracts\Auth\Authenticatable;
use Konventix\Content\Enums\Audience;
use Konventix\Content\Models\ContentEntry;
use Konventix\Platform\Enums\CommentMode;
use Konventix\Platform\Enums\InteractionKind;
use Konventix\Platform\Interactions\LimitsInteractions;
use Konventix\Platform\Interactions\SubjectDescription;
use Konventix\Platform\Interactions\SubjectType;
use LogicException;

/**
 * A news entry as an interactions subject (ADR-0076). Only a live entry is
 * a subject, and a members-only one only to a signed-in viewer (D-CNT-07).
 * Comments only; the mode is the entry's own `comments_enabled` switch
 * (D-INT-05), so news keeps the setting it always had.
 */
final class EntrySubjectType implements LimitsInteractions, SubjectType
{
    public function module(): string
    {
        return 'content';
    }

    public function type(): string
    {
        return 'entry';
    }

    public function exists(string $id): bool
    {
        return ContentEntry::query()->live()->whereKey($id)->exists();
    }

    public function canView(?Authenticatable $user, string $id): bool
    {
        $entry = ContentEntry::query()->live()->find($id);

        return $entry !== null && ($entry->audience !== Audience::LoggedIn || $user !== null);
    }

    public function canInteract(Authenticatable $user, string $id): bool
    {
        return $this->canView($user, $id);
    }

    public function commentMode(string $id): CommentMode
    {
        return ContentEntry::query()->whereKey($id)->value('comments_enabled') ? CommentMode::Open : CommentMode::Off;
    }

    public function allows(InteractionKind $kind): bool
    {
        return $kind === InteractionKind::Comment;
    }

    public function describe(string $id): SubjectDescription
    {
        $entry = ContentEntry::withoutBrandScope()->whereKey($id)->first();

        return new SubjectDescription(
            label: $entry === null ? __('News entry') : $entry->title,
            url: $entry === null ? null : route('content.show', ['slug' => $entry->slug], absolute: false),
        );
    }

    public function removeSubject(string $id, string $reason, ?string $moderatorUserId): void
    {
        throw new LogicException('Unpublishing is an editorial act, not a moderation verb.');
    }
}
