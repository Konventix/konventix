<?php

declare(strict_types=1);

namespace Konventix\Community\Interactions;

use Illuminate\Contracts\Auth\Authenticatable;
use Konventix\Community\Models\CommunityProfile;
use Konventix\Community\Profiles\ProfileAccess;
use Konventix\Platform\Enums\CommentMode;
use Konventix\Platform\Enums\InteractionKind;
use Konventix\Platform\Interactions\HasSubjectOwner;
use Konventix\Platform\Interactions\LimitsInteractions;
use Konventix\Platform\Interactions\SubjectDescription;
use Konventix\Platform\Interactions\SubjectType;
use LogicException;

/**
 * A profile wall as an interactions subject (ADR-0076; ADR-0052 §2: wall
 * comments are internal-scope under every profile visibility, so reading
 * them already needs membership). Comments only; the wall's owner may
 * delete any comment on it, the rule the wall always had.
 */
final class ProfileSubjectType implements HasSubjectOwner, LimitsInteractions, SubjectType
{
    public function module(): string
    {
        return 'community';
    }

    public function type(): string
    {
        return 'profile';
    }

    public function exists(string $id): bool
    {
        return CommunityProfile::query()->whereKey($id)->exists();
    }

    public function canView(?Authenticatable $user, string $id): bool
    {
        return (app(ProfileAccess::class)->resolveById($id, $user)['viewerIsMember'] ?? false) === true;
    }

    public function canInteract(Authenticatable $user, string $id): bool
    {
        return $this->canView($user, $id);
    }

    public function commentMode(string $id): CommentMode
    {
        return CommentMode::Open;
    }

    public function allows(InteractionKind $kind): bool
    {
        return $kind === InteractionKind::Comment;
    }

    public function ownerId(string $id): string
    {
        return $id;
    }

    public function describe(string $id): SubjectDescription
    {
        $username = CommunityProfile::query()->whereKey($id)->value('username');

        return new SubjectDescription(
            label: $username === null ? __('Profile') : '@'.$username,
            url: $username === null ? null : '/u/'.$username,
        );
    }

    public function removeSubject(string $id, string $reason, string $moderatorUserId): void
    {
        throw new LogicException('A profile is not removed through moderation.');
    }
}
