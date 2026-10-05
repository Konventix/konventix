<?php

declare(strict_types=1);

namespace Konventix\Community\Rooms;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Str;
use Konventix\Community\Models\Room;
use Konventix\Community\Providers\CommunityServiceProvider;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Data\ActiveEventData;
use Konventix\Platform\Hub\ActiveEventContext;
use Konventix\Platform\Rooms\RoomSubjectDescription;
use Konventix\Platform\Rooms\RoomSubjectKind;
use Konventix\Platform\Rooms\RoomSubjectType;

/**
 * The event shoutbox as a room subject (ADR-0078): today's rule, unchanged
 * (design §6, D-COM-03). Reading and writing is admission to that very
 * event, asked of Platform's `ActiveEventContext` for the ambient viewer —
 * never the badge (ADR-0067 decision 2). The moderation capability is
 * `RoomAccess`'s, so this type moderates nothing of its own.
 *
 * Community keeps no event catalogue, so `exists()` only checks the id's
 * shape: the shoutbox surface derives the id from the viewer's own running
 * event, and `canRead()` — admission to exactly that event — is what keeps
 * an invented id from opening anything.
 */
final class EventRoomSubject implements RoomSubjectType
{
    /** D-COM-05 / spec A7.4. */
    public const int RETENTION_DAYS = 30;

    public function module(): string
    {
        return CommunityServiceProvider::moduleName();
    }

    public function kind(): RoomSubjectKind
    {
        return RoomSubjectKind::Event;
    }

    public function exists(string $subjectId): bool
    {
        return Str::isUlid($subjectId);
    }

    /**
     * Brand: the room's own when one exists (the console and the sweep have
     * no resolved brand), else the resolved brand of a first read.
     */
    public function describe(string $subjectId): RoomSubjectDescription
    {
        $brandId = Room::withoutBrandScope()
            ->where('subject_type', RoomSubjectKind::Event)
            ->where('subject_id', $subjectId)
            ->value('brand_id');

        return new RoomSubjectDescription(
            brandId: is_string($brandId) ? $brandId : (string) app(BrandContext::class)->id(),
            eventId: $subjectId,
            title: __('Shoutbox'),
            url: route('community.shoutbox.show', absolute: false),
            retentionDays: self::RETENTION_DAYS,
        );
    }

    public function canRead(Authenticatable $user, string $subjectId): bool
    {
        $viewer = auth()->id();
        $subject = $user->getAuthIdentifier();

        // The person is pinned, not assumed: the context answers for
        // `auth()->id()`, so a caller naming somebody else is refused.
        if ($viewer === null || ! is_scalar($subject) || (string) $viewer !== (string) $subject) {
            return false;
        }

        return app(ActiveEventContext::class)
            ->all()
            ->contains(fn (ActiveEventData $event): bool => $event->eventId === $subjectId);
    }

    /** The wall's own state (lock, close) is `PostMessage`'s, not the subject's. */
    public function canWrite(Authenticatable $user, string $subjectId): bool
    {
        return $this->canRead($user, $subjectId);
    }

    public function canModerate(Authenticatable $user, string $subjectId): bool
    {
        return false;
    }

    public function roleOf(Authenticatable $user, string $subjectId): ?string
    {
        return null;
    }
}
