<?php

declare(strict_types=1);

namespace Konventix\Competition\Rooms;

use Illuminate\Contracts\Auth\Authenticatable;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\EventSummary;
use Konventix\Competition\Providers\CompetitionServiceProvider;
use Konventix\Competition\Rooms\Concerns\AnswersForCompetitionRooms;
use Konventix\Platform\Rooms\RoomSubjectDescription;
use Konventix\Platform\Rooms\RoomSubjectKind;
use Konventix\Platform\Rooms\RoomSubjectType;

/**
 * A competition's room (spec A3.2, ADR-0078): exists once the competition
 * left `draft`; read by the members of its active entrants and the desk;
 * written while it is neither finished nor cancelled; moderated by the
 * desk. Entrants only — non-entrants never see it (operator, 2026-10-05).
 *
 * `exists()`/`describe()` answer for any brand (listeners, the sweep, the
 * GDPR export and the console resolve none) and `describe()` always names
 * the competition's event, so the room closes on `EventConcluded` and is
 * swept. The `can*()` answers are for the brand this request may reach
 * (`AnswersForCompetitionRooms::reachable()`), so another brand's
 * competition is simply absent.
 */
final class CompetitionRoomSubject implements RoomSubjectType
{
    use AnswersForCompetitionRooms;

    /** Spec A7.4: 30 days after the event concludes. */
    public const int RETENTION_DAYS = 30;

    public function module(): string
    {
        return CompetitionServiceProvider::moduleName();
    }

    public function kind(): RoomSubjectKind
    {
        return RoomSubjectKind::Competition;
    }

    public function exists(string $subjectId): bool
    {
        return $this->readPublished($subjectId) !== null;
    }

    public function describe(string $subjectId): RoomSubjectDescription
    {
        /** @var Competition $competition */
        $competition = Competition::withoutBrandScope()->findOrFail($subjectId);

        $slug = EventSummary::withoutBrandScope()
            ->forBrand($competition->brand_id)
            ->where('event_id', $competition->event_id)
            ->value('slug');

        return new RoomSubjectDescription(
            brandId: $competition->brand_id,
            eventId: $competition->event_id,
            title: $competition->name,
            url: is_string($slug)
                ? route('competition.page', ['slug' => $slug, 'competition' => $competition->slug], absolute: false)
                : null,
            retentionDays: self::RETENTION_DAYS,
        );
    }

    public function brandOf(string $subjectId): ?string
    {
        $brandId = Competition::withoutBrandScope()->whereKey($subjectId)->value('brand_id');

        return is_string($brandId) ? $brandId : null;
    }

    public function canRead(Authenticatable $user, string $subjectId): bool
    {
        $competition = $this->visible($subjectId);

        if ($competition === null) {
            return false;
        }

        return $this->isStaff($user) || $this->memo()->remember(
            'entrant:'.$competition->id.':'.$this->userKey($user),
            fn (): bool => Entrant::withoutBrandScope()
                ->forBrand($competition->brand_id)
                ->where('competition_id', $competition->id)
                ->whereIn('state', $this->activeStates())
                ->whereIn('competition_team_id', $this->teamsOf($user, $competition->brand_id))
                ->exists(),
        );
    }

    public function canWrite(Authenticatable $user, string $subjectId): bool
    {
        $competition = $this->visible($subjectId);

        return $competition !== null
            && ! in_array($competition->status, [CompetitionStatus::Finished, CompetitionStatus::Cancelled], true)
            && $this->canRead($user, $subjectId);
    }

    public function canModerate(Authenticatable $user, string $subjectId): bool
    {
        return $this->visible($subjectId) !== null && $this->isStaff($user);
    }

    public function roleOf(Authenticatable $user, string $subjectId): ?string
    {
        return $this->canModerate($user, $subjectId) ? 'staff' : null;
    }

    public function rolesOf(array $users, string $subjectId): array
    {
        if ($this->visible($subjectId) === null) {
            return [];
        }

        $roles = [];

        foreach ($users as $user) {
            if ($this->isStaff($user)) {
                $roles[$this->userKey($user)] = 'staff';
            }
        }

        return $roles;
    }

    /**
     * The published competition, when this request may answer for its brand.
     */
    private function visible(string $subjectId): ?Competition
    {
        $competition = $this->published($subjectId);

        return $competition !== null && $this->reachable($competition->brand_id) ? $competition : null;
    }

    /** The competition once it left `draft`, for any brand, read once per request. */
    private function published(string $subjectId): ?Competition
    {
        $competition = $this->competitionOf($subjectId);

        return $competition !== null && $competition->status !== CompetitionStatus::Draft ? $competition : null;
    }

    /** The same, read afresh: `exists()` is never remembered. */
    private function readPublished(string $subjectId): ?Competition
    {
        $competition = $this->readCompetition($subjectId);

        return $competition !== null && $competition->status !== CompetitionStatus::Draft ? $competition : null;
    }
}
