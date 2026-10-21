<?php

declare(strict_types=1);

namespace Konventix\Competition\Blocks;

use Illuminate\Support\Collection;
use Konventix\Competition\Data\Blocks\CompetitionCardData;
use Konventix\Competition\Data\Blocks\ParticipantMemberData;
use Konventix\Competition\Data\Blocks\ParticipantTeamData;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Enums\SignupState;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\EventSummary;
use Konventix\Competition\Models\ParticipantProfile;
use Konventix\Competition\Models\Stage;
use Konventix\Platform\Blocks\ViewerIndependent;
use Konventix\Platform\Modules\ModuleGate;

/**
 * What the four Competition page-builder blocks read (D-CMP-46), in one
 * place so they cannot disagree with each other or with the public pages.
 *
 * **Visibility.** A block names an event's competitions on a page addressed
 * by no event, so it owes the *listing* rule — the same one
 * `tickets-for-event` owes: the event is a publicly listed one
 * ({@see EventSummary::scopeListedPublicly()}: a published, running or
 * concluded event whose visibility is `public`), and a draft competition is
 * nobody's business ({@see CompetitionStatus::isPubliclyVisible()}). An id
 * this brand does not have, a draft, and an event that is not listed all read
 * as "not found" — the block renders nothing, and a hand-edited row cannot
 * take a public page down.
 *
 * **Brand.** Every read here runs under the ambient brand's scope, which is
 * exactly the right filter on a brand host: another brand's competition is
 * simply not there.
 *
 * **Viewer.** Nothing here reads the viewer. A page-builder block that does
 * would not be {@see ViewerIndependent}, and these
 * four are: the rendering is shared by every visitor of the brand.
 */
final class CompetitionBlockReader
{
    /** The participant list shows this many teams; the competition's page has all of them. */
    public const int MAX_LISTED_TEAMS = 100;

    /**
     * An event the blocks may name, or null.
     */
    public function listedEvent(string $eventId): ?EventSummary
    {
        if ($eventId === '') {
            return null;
        }

        /** @var EventSummary|null */
        return EventSummary::query()->listedPublicly()->where('event_id', $eventId)->first();
    }

    /**
     * A competition the blocks may name, with its event, or null.
     *
     * @return array{0: Competition, 1: EventSummary}|null
     */
    public function listedCompetition(string $competitionId): ?array
    {
        if ($competitionId === '') {
            return null;
        }

        /** @var Competition|null $competition */
        $competition = Competition::query()->whereKey($competitionId)->first();

        if ($competition === null || ! $competition->status->isPubliclyVisible()) {
            return null;
        }

        $event = $this->listedEvent($competition->event_id);

        return $event === null ? null : [$competition, $event];
    }

    /**
     * Every competition of the event that is not a draft, soonest start
     * first (the tournament overview's order).
     *
     * @return Collection<int, Competition>
     */
    public function competitionsOf(EventSummary $event): Collection
    {
        /** @var Collection<int, Competition> */
        return Competition::query()
            ->where('event_id', $event->event_id)
            ->where('status', '!=', CompetitionStatus::Draft->value)
            ->orderByRaw('starts_at IS NULL')
            ->orderBy('starts_at')
            ->orderBy('name')
            ->get();
    }

    /**
     * The cards of these competitions, in the order given — their
     * disciplines, first stages and entry counts read once for the lot.
     *
     * @param  iterable<Competition>  $competitions
     * @return list<CompetitionCardData>
     */
    public function cards(iterable $competitions, EventSummary $event): array
    {
        $rows = collect($competitions)->values();

        if ($rows->isEmpty()) {
            return [];
        }

        $ids = $rows->pluck('id')->all();
        $now = now();

        $disciplines = Discipline::query()
            ->whereIn('id', $rows->pluck('discipline_id')->unique()->values()->all())
            ->get()
            ->keyBy('id');

        $formats = Stage::query()
            ->whereIn('competition_id', $ids)
            ->orderBy('sequence')
            ->get()
            ->groupBy('competition_id')
            ->map(static fn (Collection $stages): ?string => $stages->first()?->format);

        /** @var Collection<string, int> $entrants */
        $entrants = Entrant::query()
            ->whereIn('competition_id', $ids)
            ->whereIn('state', Entrant::slotHoldingStates())
            ->selectRaw('competition_id, count(*) as aggregate')
            ->groupBy('competition_id')
            ->pluck('aggregate', 'competition_id');

        return array_values($rows->map(function (Competition $competition) use ($event, $now, $disciplines, $formats, $entrants): CompetitionCardData {
            /** @var Discipline|null $discipline */
            $discipline = $disciplines->get($competition->discipline_id);
            $held = (int) ($entrants[$competition->id] ?? 0);

            return new CompetitionCardData(
                slug: $competition->slug,
                name: $competition->name,
                url: $this->urlOf($event, $competition),
                disciplineName: $discipline->name ?? '—',
                teamSize: $discipline->team_size ?? 1,
                format: $formats->get($competition->id),
                state: SignupState::of($competition, $held, $now),
                entrants: $held,
                maxEntrants: $competition->max_entrants,
                signupOpensAt: $competition->signup_opens_at?->toIso8601String(),
                signupClosesAt: $competition->signup_closes_at?->toIso8601String(),
                startsAt: $competition->starts_at?->toIso8601String(),
            );
        })->all());
    }

    /** One competition's card. */
    public function card(Competition $competition, EventSummary $event): CompetitionCardData
    {
        return $this->cards([$competition], $event)[0];
    }

    /** The competition's page, relative to the brand's host. */
    public function urlOf(EventSummary $event, Competition $competition): string
    {
        return route('competition.page', ['slug' => $event->slug, 'competition' => $competition->slug], absolute: false);
    }

    /** The event's tournament overview, relative to the brand's host. */
    public function overviewUrlOf(EventSummary $event): string
    {
        return route('competition.event.tournaments', ['slug' => $event->slug], absolute: false);
    }

    /**
     * The teams holding a slot in the competition — the rows its public page
     * lists — by seed and then by name, at most {@see self::MAX_LISTED_TEAMS}
     * of them. A player is the handle and nothing else (ADR-0065), and only
     * when the block lists players at all; the invite code and every id stay
     * where they are.
     *
     * @return array{teams: list<ParticipantTeamData>, more: int}
     */
    public function participants(Competition $competition, bool $showMembers): array
    {
        /** @var Collection<int, Entrant> $entrants */
        $entrants = Entrant::query()
            ->where('competition_id', $competition->id)
            ->whereIn('state', Entrant::slotHoldingStates())
            ->get(['id', 'competition_team_id', 'state', 'seed']);

        /** @var Collection<string, CompetitionTeam> $teams */
        $teams = CompetitionTeam::query()
            ->whereIn('id', $entrants->pluck('competition_team_id')->unique()->values()->all())
            ->get(['id', 'name'])
            ->keyBy('id');

        $ordered = $entrants
            ->filter(static fn (Entrant $entrant): bool => $teams->has($entrant->competition_team_id))
            ->sortBy(static fn (Entrant $entrant): array => [
                $entrant->seed === null ? 1 : 0,
                $entrant->seed ?? 0,
                mb_strtolower((string) $teams->get($entrant->competition_team_id)?->name),
            ])
            ->values();

        $listed = $ordered->take(self::MAX_LISTED_TEAMS);
        $rosters = $showMembers ? $this->handlesOf(array_values($listed->pluck('competition_team_id')->map(strval(...))->all())) : [];

        return [
            'teams' => array_values($listed->map(static fn (Entrant $entrant): ParticipantTeamData => new ParticipantTeamData(
                name: (string) $teams->get($entrant->competition_team_id)?->name,
                incomplete: $entrant->state === EntrantState::Incomplete,
                members: $rosters[$entrant->competition_team_id] ?? [],
            ))->all()),
            'more' => max(0, $ordered->count() - self::MAX_LISTED_TEAMS),
        ];
    }

    /**
     * Each team's players as handles, oldest member first. A person whose
     * profile is erased, or never arrived, has no handle and is listed as a
     * player without one; a profile link exists only where Community does
     * (ADR-0065 §2).
     *
     * @param  list<string>  $teamIds
     * @return array<string, list<ParticipantMemberData>>
     */
    private function handlesOf(array $teamIds): array
    {
        $members = CompetitionTeamMember::query()
            ->whereIn('competition_team_id', $teamIds)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['competition_team_id', 'user_id']);

        /** @var array<string, string|null> $handles */
        $handles = ParticipantProfile::query()
            ->whereIn('user_id', $members->pluck('user_id')->unique()->values()->all())
            ->whereNull('anonymized_at')
            ->pluck('username', 'user_id')
            ->all();

        $linkable = app(ModuleGate::class)->isActive('community');
        $rosters = [];

        foreach ($members as $member) {
            $handle = $handles[$member->user_id] ?? null;
            $handle = is_string($handle) && $handle !== '' ? $handle : null;

            $rosters[$member->competition_team_id][] = new ParticipantMemberData(
                handle: $handle,
                profileUrl: $handle !== null && $linkable ? '/u/'.$handle : null,
            );
        }

        return $rosters;
    }

    /**
     * How long a rendering of these competitions stays true: until the next
     * moment one of them changes state on the clock — a signup window opening
     * or closing — at most `$maxSeconds`, at least one. Only a `Published`
     * competition flips on the clock; every other state is the organizer's
     * move and is picked up when the shared rendering expires.
     *
     * Rounded up, so the rendering is never kept past the boundary by more
     * than the second it was rounded by (`PublicOffers::ttlFor()`'s rule).
     *
     * @param  iterable<Competition>  $competitions  rows with `status`, `signup_opens_at` and `signup_closes_at`
     */
    public function ttlFor(iterable $competitions, int $maxSeconds): int
    {
        $now = now();
        $next = null;

        foreach ($competitions as $competition) {
            if ($competition->status !== CompetitionStatus::Published) {
                continue;
            }

            foreach ([$competition->signup_opens_at, $competition->signup_closes_at] as $boundary) {
                if ($boundary !== null && $boundary->greaterThan($now) && ($next === null || $boundary->lessThan($next))) {
                    $next = $boundary;
                }
            }
        }

        if ($next === null) {
            return max(1, $maxSeconds);
        }

        return (int) max(1, min($maxSeconds, ceil($now->diffInSeconds($next))));
    }

    /**
     * {@see self::ttlFor()} over an event's competitions.
     */
    public function ttlForEvent(string $eventId, int $maxSeconds): int
    {
        return $this->ttlFor($this->clockRowsWhere('event_id', $eventId), $maxSeconds);
    }

    /**
     * {@see self::ttlFor()} over one competition.
     */
    public function ttlForCompetition(string $competitionId, int $maxSeconds): int
    {
        return $this->ttlFor($this->clockRowsWhere('id', $competitionId), $maxSeconds);
    }

    /**
     * @return Collection<int, Competition>
     */
    private function clockRowsWhere(string $column, string $value): Collection
    {
        if ($value === '') {
            return new Collection;
        }

        /** @var Collection<int, Competition> */
        return Competition::query()
            ->where($column, $value)
            ->where('status', CompetitionStatus::Published->value)
            ->get(['id', 'status', 'signup_opens_at', 'signup_closes_at']);
    }
}
