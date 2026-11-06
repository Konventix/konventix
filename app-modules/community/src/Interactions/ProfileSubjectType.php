<?php

declare(strict_types=1);

namespace Konventix\Community\Interactions;

use Illuminate\Contracts\Auth\Authenticatable;
use Konventix\Community\Actions\HideProfile;
use Konventix\Community\Actions\RequestProfileFieldsReset;
use Konventix\Community\Models\CommunityProfile;
use Konventix\Community\Profiles\ProfileAccess;
use Konventix\Community\Profiles\ProfileFields;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Enums\CommentMode;
use Konventix\Platform\Enums\InteractionKind;
use Konventix\Platform\Interactions\HasSubjectOwner;
use Konventix\Platform\Interactions\LimitsInteractions;
use Konventix\Platform\Interactions\ModeratesSubjectInBrand;
use Konventix\Platform\Interactions\ResetsSubjectFields;
use Konventix\Platform\Interactions\SubjectDescription;
use Konventix\Platform\Interactions\SubjectType;
use LogicException;

/**
 * A profile wall as an interactions subject (ADR-0076; ADR-0052 §2: wall
 * comments are internal-scope under every profile visibility, so reading
 * them already needs membership). Comments and reports; the wall's owner may
 * delete any comment on it, the rule the wall always had, and never reports
 * their own page (`Report::onSubject()`, via `ownerId()`). A moderator blocks
 * a reported profile per brand (#110, `HideProfile`) or resets chosen fields
 * of it (`RequestProfileFieldsReset`, which asks Identity to do it).
 */
final class ProfileSubjectType implements HasSubjectOwner, LimitsInteractions, ModeratesSubjectInBrand, ResetsSubjectFields, SubjectType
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
            // Offered for any profile: whether it is blocked is per brand and
            // `describe()` runs with no brand; `HideProfile` is idempotent.
            removable: $profile !== null,
            removeLabel: __('Block profile'),
            resettable: $profile === null ? [] : ProfileFields::labels(),
        );
    }

    public function removeSubject(string $id, string $reason, ?string $moderatorUserId): void
    {
        throw new LogicException('A profile is blocked through removeSubjectInBrand(), which names the brand.');
    }

    public function removeSubjectInBrand(string $id, string $reason, ?string $moderatorUserId, string $brandId): void
    {
        // ResolveReport runs behind the console's `moderate-interactions` gate and
        // names the moderator; a subject type reaches Community's Actions only as a
        // named system actor (ADR-0015), so the audit entry carries the moderator
        // as the event's actor and the block as a system act.
        app(ActionDispatcher::class)
            ->as(Actor::system('community:profile-moderation'))
            ->dispatch(HideProfile::class, $id, $brandId, $reason, $moderatorUserId);
    }

    /**
     * @param  list<string>  $fields
     * @return list<string>
     */
    public function resetSubjectFields(string $id, array $fields, string $reason, ?string $moderatorUserId, string $brandId): array
    {
        // Same as the block: a named system actor, the moderator rides in the event.
        /** @var list<string> $skipped */
        $skipped = app(ActionDispatcher::class)
            ->as(Actor::system('community:profile-moderation'))
            ->dispatch(RequestProfileFieldsReset::class, $id, $brandId, $fields, $reason, $moderatorUserId);

        $labels = ProfileFields::labels();

        return array_map(static fn (string $key): string => (string) ($labels[$key] ?? $key), $skipped);
    }
}
