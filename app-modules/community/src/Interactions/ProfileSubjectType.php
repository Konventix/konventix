<?php

declare(strict_types=1);

namespace Konventix\Community\Interactions;

use Illuminate\Contracts\Auth\Authenticatable;
use Konventix\Community\Models\CommunityProfile;
use Konventix\Community\Profiles\ProfileAccess;
use Konventix\Community\Profiles\ProfileFields;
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
 * them already needs membership). Comments and reports; the wall's owner may
 * delete any comment on it, the rule the wall always had, and never reports
 * their own page (`Report::onSubject()`, via `ownerId()`).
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
        return in_array($kind, [InteractionKind::Comment, InteractionKind::Report], true);
    }

    public function ownerId(string $id): string
    {
        return $id;
    }

    public function describe(string $id): SubjectDescription
    {
        $profile = CommunityProfile::query()->whereKey($id)->first();

        return new SubjectDescription(
            label: $profile === null ? __('Profile') : '@'.$profile->username,
            url: $profile === null ? null : '/u/'.$profile->username,
            excerpt: $profile === null ? null : ProfileFields::excerpt($profile),
        );
    }

    public function removeSubject(string $id, string $reason, string $moderatorUserId): void
    {
        throw new LogicException('A profile is not removed through moderation.');
    }
}
