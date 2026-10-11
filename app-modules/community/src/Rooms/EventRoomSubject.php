<?php

declare(strict_types=1);

namespace Konventix\Community\Rooms;

use Illuminate\Contracts\Auth\Authenticatable;
use Konventix\Community\Models\EventSummary;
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
 * Community keeps no event catalogue of Event's, but its own read model
 * (`EventSummary`, projected from Event's contract events, ADR-0004): an event
 * **exists** when that table lists it and — with a brand resolved — lists it
 * on that brand (final review C1, 0.21.0). A shape check is not enough: the
 * room index `(subject_type, subject_id)` is not brand-scoped, so a room made
 * for another brand's event id would shut that brand's shoutbox for good.
 * `RoomResolver::ensure()` creates a room only where this says so.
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
        $summary = EventSummary::withoutBrandScope()->where('event_id', $subjectId);
        $brandId = app(BrandContext::class)->id();

        // The console and the sweep resolve no brand and read by id.
        return ($brandId === null ? $summary : $summary->where('brand_id', $brandId))->exists();
    }

    public function brandOf(string $subjectId): ?string
    {
        // One read of the event's summary, filtered by the resolved brand as
        // `exists()` is; no description is built.
        $summary = EventSummary::withoutBrandScope()->where('event_id', $subjectId);
        $brandId = app(BrandContext::class)->id();
        $found = ($brandId === null ? $summary : $summary->where('brand_id', $brandId))->value('brand_id');

        return is_string($found) ? $found : null;
    }

    /**
     * Brand: the room's own when one exists (the console and the sweep have
     * no resolved brand), else the brand the event belongs to, else the
     * resolved brand (a caller that skipped `exists()`).
     */
    public function describe(string $subjectId): RoomSubjectDescription
    {
        $brandId = Room::withoutBrandScope()
            ->where('subject_type', RoomSubjectKind::Event)
            ->where('subject_id', $subjectId)
            ->value('brand_id')
            ?? EventSummary::withoutBrandScope()->where('event_id', $subjectId)->value('brand_id');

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

    public function rolesOf(array $users, string $subjectId): array
    {
        return [];
    }
}
