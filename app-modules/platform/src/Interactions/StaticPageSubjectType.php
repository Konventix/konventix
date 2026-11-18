<?php

declare(strict_types=1);

namespace Konventix\Platform\Interactions;

use Illuminate\Contracts\Auth\Authenticatable;
use Konventix\Platform\Enums\CommentMode;
use Konventix\Platform\Models\StaticPage;
use Konventix\Platform\Pages\PageAccess;
use LogicException;

/**
 * A brand's static page as an interactions subject (ADR-0076, #802): the
 * same like, report and comment section the gallery has, under the page's
 * blocks. Only a published page is a subject, and who may see it is
 * {@see PageAccess}'s answer, so a members-only or registrants-only page
 * keeps its discussion behind the same door as its blocks (a refusal is a
 * 404 like the page's own). The mode is the page's `comments_enabled`
 * switch (off by default): with it off the page shows nothing and takes no
 * interaction at all, because the public page only builds the section when
 * the switch is on and `commentMode()` follows it for the JSON endpoints.
 *
 * Reactions and reports are not limited separately: a page that opened its
 * discussion opens all three, as the gallery does (D-INT-05). "Remove
 * subject" is not offered: unpublishing a page is an editorial act, as it
 * is for a news entry.
 */
final class StaticPageSubjectType implements SubjectType
{
    public function module(): string
    {
        return 'platform';
    }

    public function type(): string
    {
        return 'page';
    }

    public function exists(string $id): bool
    {
        return StaticPage::query()->published()->whereKey($id)->exists();
    }

    public function canView(?Authenticatable $user, string $id): bool
    {
        $page = StaticPage::query()->published()->find($id);

        return $page !== null && app(PageAccess::class)->allows($page, $user === null ? null : (string) $user->getAuthIdentifier());
    }

    public function canInteract(Authenticatable $user, string $id): bool
    {
        return $this->canView($user, $id);
    }

    public function commentMode(string $id): CommentMode
    {
        return StaticPage::query()->whereKey($id)->value('comments_enabled') ? CommentMode::Open : CommentMode::Off;
    }

    /** `describe()` runs on the operator host: no ambient brand there. */
    public function describe(string $id): SubjectDescription
    {
        $page = StaticPage::withoutBrandScope()->find($id);

        return new SubjectDescription(
            label: $page === null ? __('Removed page') : $page->title,
            url: $page === null ? null : route('platform.pages.show', ['slug' => $page->slug], absolute: false),
        );
    }

    public function removeSubject(string $id, string $reason, ?string $moderatorUserId): void
    {
        throw new LogicException('Unpublishing a page is an editorial act, not a moderation verb.');
    }
}
