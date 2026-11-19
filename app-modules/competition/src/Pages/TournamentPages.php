<?php

declare(strict_types=1);

namespace Konventix\Competition\Pages;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\Str;
use Konventix\Competition\Data\BracketConnectionData;
use Konventix\Competition\Data\BracketData;
use Konventix\Competition\Data\BracketMatchData;
use Konventix\Competition\Data\BracketSideData;
use Konventix\Competition\Data\CompetitionDetailData;
use Konventix\Competition\Data\CompetitionPageData;
use Konventix\Competition\Data\CompetitionViewerData;
use Konventix\Competition\Data\DeskStandingData;
use Konventix\Competition\Data\EnteredTeamData;
use Konventix\Competition\Data\EventRefData;
use Konventix\Competition\Data\EventTournamentsPageData;
use Konventix\Competition\Data\GrandPrixDetailData;
use Konventix\Competition\Data\InterestedPersonData;
use Konventix\Competition\Data\MatchConnectData;
use Konventix\Competition\Data\MatchHistoryRowData;
use Konventix\Competition\Data\MatchPageData;
use Konventix\Competition\Data\MatchViewerData;
use Konventix\Competition\Data\PublicStageData;
use Konventix\Competition\Data\RosterMemberData;
use Konventix\Competition\Data\TeamMatchData;
use Konventix\Competition\Data\TeamOptionData;
use Konventix\Competition\Data\TeamPageData;
use Konventix\Competition\Data\TournamentCardData;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Enums\MatchHistoryKind;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Enums\ProofPolicy;
use Konventix\Competition\Enums\ReportSource;
use Konventix\Competition\Enums\ResultSubmissionMode;
use Konventix\Competition\Enums\TeamRole;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionInterest;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\CompetitionPrize;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\EligibleRegistration;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\EventSummary;
use Konventix\Competition\Models\LinkedIdentity;
use Konventix\Competition\Models\MatchConnection;
use Konventix\Competition\Models\MatchHistoryEntry;
use Konventix\Competition\Models\MatchResultReport;
use Konventix\Competition\Models\MatchServer;
use Konventix\Competition\Models\MatchSlot;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Models\Standing;
use Konventix\Competition\Prizes\PrizeShowcase;
use Konventix\Competition\Rooms\MatchRoomSubject;
use Konventix\Competition\Seeding\StageCompletion;
use Konventix\Competition\Standings\GrandPrixAdvancement;
use Konventix\Competition\Support\ParticipantHandles;
use Konventix\Competition\Teams\JoinLink;
use Konventix\Competition\Teams\UnnamedTicketOffer;
use Konventix\Platform\Caching\BrandCache;

/**
 * The read side of the public and participant pages (design §10, D-CMP-22).
 *
 * **This runs on the brand's own host**, so `BrandScope` is left on and is
 * exactly the right filter: a competition, team or match of another brand is
 * not there, and every lookup that misses is a 404 — never a 403, which on a
 * ULID would answer whether it names something. A draft competition is not
 * there either (§4: "Not visible"), and neither is a competition of another
 * event under this event's slug.
 *
 * The bracket is built once per page as `BracketData` and handed to both of
 * its renderings — the canvas and the table read the same matches, so they
 * cannot disagree about who plays whom (D-CMP-22). Names are read in one
 * query each for the whole field, as the desk does, rather than per match.
 *
 * People come from `ParticipantProfile` (§10), never from Identity, and as
 * handles — `username` and a profile link where Community is on, never the
 * display name (ADR-0065): the props of a public page are public.
 * Prizes and sponsors come from `Prizes\PrizeShowcase` (competition sponsors
 * and prizes design §5).
 */
final class TournamentPages
{
    /** §10 "Freshness": Inertia polling every 30 s while `Running`. */
    public const int POLL_SECONDS = 30;

    /** 0.24.2: the public part of a polled page is shared by every viewer for this long. */
    public const int PUBLIC_TTL_SECONDS = 15;

    /** Competition sponsors and prizes design §5: logos per overview card before "+N". */
    public const int CARD_SPONSORS = 3;

    public function __construct(
        private readonly PrizeShowcase $showcase,
        private readonly ParticipantHandles $handles,
    ) {}

    /**
     * Every competition of the event that is not a draft, soonest first.
     */
    public function index(EventSummary $event): EventTournamentsPageData
    {
        /** @var Collection<int, Competition> $competitions */
        $competitions = Competition::query()
            ->where('event_id', $event->event_id)
            ->where('status', '!=', CompetitionStatus::Draft->value)
            ->orderByRaw('starts_at IS NULL')
            ->orderBy('starts_at')
            ->orderBy('name')
            ->get();

        $ids = $competitions->modelKeys();

        $disciplines = Discipline::query()
            ->whereIn('id', $competitions->pluck('discipline_id')->unique())
            ->get()
            ->keyBy('id');

        $formats = Stage::query()
            ->whereIn('competition_id', $ids)
            ->orderBy('sequence')
            ->get()
            ->groupBy('competition_id')
            ->map(fn (Collection $stages): string => (string) $stages->first()?->format);

        /** @var BaseCollection<string, int> $entrants */
        $entrants = Entrant::query()
            ->whereIn('competition_id', $ids)
            ->whereIn('state', Entrant::slotHoldingStates())
            ->selectRaw('competition_id, count(*) as aggregate')
            ->groupBy('competition_id')
            ->pluck('aggregate', 'competition_id');

        $sponsors = $this->showcase->sponsorsFor(array_values($competitions->all()), now());

        /** @var list<string> $withPrizes */
        $withPrizes = CompetitionPrize::query()
            ->whereIn('competition_id', $ids)
            ->distinct()
            ->pluck('competition_id')
            ->map(strval(...))
            ->all();

        return new EventTournamentsPageData(
            event: $this->eventRef($event),
            competitions: $competitions->map(function (Competition $competition) use ($disciplines, $formats, $entrants, $sponsors, $withPrizes): TournamentCardData {
                /** @var Discipline|null $discipline */
                $discipline = $disciplines->get($competition->discipline_id);

                return new TournamentCardData(
                    slug: $competition->slug,
                    name: $competition->name,
                    disciplineName: $discipline->name ?? '—',
                    format: $formats->get($competition->id),
                    teamSize: $discipline->team_size ?? 1,
                    status: $competition->status,
                    entrants: (int) ($entrants[$competition->id] ?? 0),
                    maxEntrants: $competition->max_entrants,
                    startsAt: $competition->starts_at?->toIso8601String(),
                    sponsors: array_slice($sponsors[$competition->id] ?? [], 0, self::CARD_SPONSORS),
                    moreSponsors: max(0, count($sponsors[$competition->id] ?? []) - self::CARD_SPONSORS),
                    hasPrizes: in_array($competition->id, $withPrizes, true),
                );
            })->values()->all(),
            pollSeconds: $competitions->contains(
                fn (Competition $competition): bool => $competition->status === CompetitionStatus::Running,
            ) ? self::POLL_SECONDS : null,
        );
    }

    /**
     * The tournaments index as plain props, cached for the poll window. Live
     * competition state is volatile, so nothing bumps this scope: the short
     * TTL is the mechanism.
     *
     * @return array<string, mixed>
     */
    public function indexProps(EventSummary $event): array
    {
        return $this->publicPart($event->brand_id, $event->event_id, 'index', fn (): array => $this->index($event)->toArray());
    }

    /**
     * The competition page as plain props: the public part from the cache
     * (built for a guest), the viewer part computed live for a signed-in user.
     *
     * @return array<string, mixed>
     */
    public function competitionPageProps(EventSummary $event, Competition $competition, ?string $userId, ?string $stageId = null): array
    {
        // Resolved before the cache key is built, so an id that names no stage
        // of this competition shares the default page's entry instead of
        // making one of its own.
        $shown = $this->stageOf($competition, $stageId);

        $props = $this->publicPart(
            $competition->brand_id,
            $event->event_id,
            'page:'.$competition->id.':'.($shown instanceof Stage ? $shown->id : '-'),
            fn (): array => $this->competitionPage($event, $competition, null, $shown)->toArray(),
        );

        if ($userId !== null) {
            $props = $this->withProfileLinksOf($props, auth()->user());
            $props['viewer'] = $this->competitionViewer(
                $competition,
                $this->stageOf($competition),
                $this->entrantsOf($competition),
                $userId,
            )->toArray();
        }

        return $props;
    }

    /**
     * The shared public part carries the profile links a guest may open. A
     * signed-in viewer may open more (a `members`-only profile) or, rarely,
     * fewer, so their links are worked out again from the handles the part
     * already holds (ADR-0065 point 2: a link that would 404 is not printed).
     *
     * @param  array<string, mixed>  $props
     * @return array<string, mixed>
     */
    private function withProfileLinksOf(array $props, ?Authenticatable $viewer): array
    {
        /** @var list<array<string, mixed>> $teams */
        $teams = $props['teams'] ?? [];
        /** @var list<array<string, mixed>> $interested */
        $interested = $props['interested'] ?? [];

        $usernames = [];

        foreach ($teams as $team) {
            /** @var list<array{username: string|null}> $members */
            $members = $team['members'] ?? [];

            foreach ($members as $member) {
                $usernames[] = $member['username'];
            }
        }

        foreach ($interested as $person) {
            $usernames[] = $person['username'];
        }

        $urls = $this->handles->profileUrlsFor(
            array_values(array_unique(array_filter($usernames, is_string(...)))),
            $viewer,
        );

        $relink = static fn (array $person): array => [
            ...$person,
            'profileUrl' => is_string($person['username'] ?? null) ? ($urls[$person['username']] ?? null) : null,
        ];

        $props['teams'] = array_map(static fn (array $team): array => [
            ...$team,
            'members' => array_map($relink, $team['members'] ?? []),
        ], $teams);
        $props['interested'] = array_map($relink, $interested);

        return $props;
    }

    /**
     * @param  Closure(): array<string, mixed>  $build
     * @return array<string, mixed>
     */
    private function publicPart(string $brandId, string $eventId, string $key, Closure $build): array
    {
        /** @var array<string, mixed> */
        return app(BrandCache::class)->rememberIn(
            $brandId,
            'tournaments:'.$eventId,
            $key.':'.app()->getLocale(),
            static fn (): array => json_decode((string) json_encode($build(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR),
            self::PUBLIC_TTL_SECONDS,
        );
    }

    /** @return Collection<int, Entrant> */
    private function entrantsOf(Competition $competition): Collection
    {
        return Entrant::query()
            ->where('competition_id', $competition->id)
            ->orderByRaw('seed IS NULL')
            ->orderBy('seed')
            ->orderBy('created_at')
            ->get();
    }

    public function competitionPage(EventSummary $event, Competition $competition, ?string $userId, ?Stage $shown = null): CompetitionPageData
    {
        $now = now();
        $stage = $shown ?? $this->stageOf($competition);

        $entrants = $this->entrantsOf($competition);

        $teams = $this->teamsOf($entrants);
        $rosters = $this->rostersOf($teams->modelKeys());

        $interests = CompetitionInterest::forCompetition($competition->brand_id, $competition->id);

        // The viewer is the guest unless the caller names a person: this page's
        // public part is cached and shared (`competitionPageProps()`), so it
        // must not depend on whoever happened to fill the cache.
        $people = $this->handles->for(
            array_values(array_unique([
                ...array_merge(...array_values($rosters) ?: [[]]),
                ...array_map(strval(...), $interests->pluck('user_id')->all()),
            ])),
            $userId === null ? null : auth()->user(),
        );

        return new CompetitionPageData(
            event: $this->eventRef($event),
            competition: $this->detail($competition, $stage),
            teams: $entrants
                ->filter(fn (Entrant $entrant): bool => in_array($entrant->state->value, Entrant::slotHoldingStates(), true))
                ->map(fn (Entrant $entrant): EnteredTeamData => new EnteredTeamData(
                    teamId: $entrant->competition_team_id,
                    name: $teams->get($entrant->competition_team_id)->name ?? '—',
                    state: $entrant->state,
                    members: array_map(
                        fn (string $memberId): RosterMemberData => $people[$memberId] ?? new RosterMemberData(null, null),
                        $rosters[$entrant->competition_team_id] ?? [],
                    ),
                ))
                ->values()
                ->all(),
            interested: $interests->map(fn (CompetitionInterest $interest): InterestedPersonData => new InterestedPersonData(
                username: ($people[$interest->user_id] ?? null)?->username,
                profileUrl: ($people[$interest->user_id] ?? null)?->profileUrl,
                note: $interest->note,
            ))->values()->all(),
            bracket: $stage === null || $stage->isLeaderboard() || ! $stage->isGenerated() ? null : $this->bracket($competition, $stage),
            standings: $stage === null ? [] : $this->standings($stage, $entrants, $teams),
            viewer: $this->competitionViewer($competition, $stage, $entrants, $userId),
            pollSeconds: $this->pollFor($competition),
            prizes: $this->showcase->prizesFor([$competition], $now)[$competition->id] ?? [],
            sponsors: $this->showcase->sponsorsFor([$competition], $now)[$competition->id] ?? [],
            stages: $this->publicStages($competition),
            stageId: $stage?->id,
        );
    }

    public function matchPage(EventSummary $event, Competition $competition, string $matchId, ?string $userId): MatchPageData
    {
        /** @var CompetitionMatch|null $match */
        $match = CompetitionMatch::query()
            ->where('competition_id', $competition->id)
            ->whereKey($matchId)
            ->first();

        abort_if($match === null, 404);

        $bracketMatch = $this->bracketMatches($competition, new Collection([$match]))[0];
        $viewer = $this->matchViewer($competition, $match, $bracketMatch, $userId);
        $server = MatchServer::query()->where('match_id', $match->id)->first();

        return new MatchPageData(
            event: $this->eventRef($event),
            competition: $this->detail($competition, $this->stageOf($competition, $match->stage_id)),
            match: $bracketMatch,
            // §8.6: the history is shown "to the sides and the desk".
            history: $viewer->position === null ? [] : $this->history($match),
            viewer: $viewer,
            pollSeconds: $this->pollFor($competition),
            // GameOps spec §9.5: where to play, for a side still playing
            // (as the hub card counts it — a withdrawn or disqualified
            // entrant's team does not get the password), and only while the
            // match can still be played.
            connect: $viewer->position === null
                || $userId === null
                || ! in_array($match->state, [MatchState::Pending, MatchState::Scheduled, MatchState::Live], true)
                || ! $this->playsInMatch($match, $userId)
                ? null
                : MatchConnectData::ofServer($server),
            // 0.21.0 spec A4.2: what is written in the room is also said in
            // the game while GameOps' session is live on TMT2 (`unhealthy` is
            // only a missing handler sign; the session is still live) — told
            // only to somebody who can write in the room (a side or the
            // desk, while the match is not over: pending, scheduled or live),
            // never to a guest, who must not learn session liveness.
            gameChatBridged: $server !== null
                && $server->match_session_id !== null
                && in_array($server->session_state, ['live', 'unhealthy'], true)
                && $this->mayWriteInMatchRoom($match, $userId),
        );
    }

    /**
     * Whether the signed-in viewer can post in the match's room: the room's
     * own answer (a side or the desk, the match not finished or cancelled,
     * the competition not ended).
     */
    private function mayWriteInMatchRoom(CompetitionMatch $match, ?string $userId): bool
    {
        $user = auth()->user();

        return $userId !== null
            && $user !== null
            && (string) $user->getAuthIdentifier() === $userId
            && (new MatchRoomSubject)->canWrite($user, $match->id);
    }

    /**
     * A team on the page of a competition it is entered in, with its matches
     * across the whole event (§10) — in every competition of the event the
     * public may see.
     */
    public function teamPage(EventSummary $event, Competition $competition, string $teamId): TeamPageData
    {
        $entered = Entrant::query()
            ->where('competition_id', $competition->id)
            ->where('competition_team_id', $teamId)
            ->exists();

        /** @var CompetitionTeam|null $team */
        $team = $entered ? CompetitionTeam::query()->whereKey($teamId)->first() : null;

        abort_if($team === null, 404);

        $roster = $team->memberUserIds();
        $people = $this->handles->for($roster, auth()->user());

        /** @var Collection<int, Competition> $competitions */
        $competitions = Competition::query()
            ->where('event_id', $team->event_id)
            ->where('status', '!=', CompetitionStatus::Draft->value)
            ->get()
            ->keyBy('id');

        $entrantIds = Entrant::query()
            ->where('competition_team_id', $team->id)
            ->whereIn('competition_id', $competitions->modelKeys())
            ->pluck('id');

        /** @var Collection<int, CompetitionMatch> $matches */
        $matches = CompetitionMatch::query()
            ->whereIn('id', MatchSlot::query()->select('competition_match_id')->whereIn('entrant_id', $entrantIds))
            ->orderByRaw('scheduled_at IS NULL')
            ->orderBy('scheduled_at')
            ->orderBy('round')
            ->orderBy('position')
            ->get();

        $matchData = [];

        foreach ($matches->groupBy('competition_id') as $competitionId => $ofCompetition) {
            /** @var Competition $owner */
            $owner = $competitions->get($competitionId);

            foreach ($this->bracketMatches($owner, $ofCompetition) as $data) {
                $matchData[] = new TeamMatchData(
                    competitionSlug: $owner->slug,
                    competitionName: $owner->name,
                    match: $data,
                );
            }
        }

        return new TeamPageData(
            event: $this->eventRef($event),
            competition: $this->detail($competition, $this->stageOf($competition)),
            teamName: $team->name,
            members: array_map(fn (string $memberId): RosterMemberData => $people[$memberId] ?? new RosterMemberData(null, null), $roster),
            matches: $matchData,
            pollSeconds: $competitions->contains(
                fn (Competition $candidate): bool => $candidate->status === CompetitionStatus::Running,
            ) ? self::POLL_SECONDS : null,
        );
    }

    /**
     * The drawn stage as both renderings read it (D-CMP-22): the matches in
     * play order and the progression graph between them.
     */
    public function bracket(Competition $competition, Stage $stage): BracketData
    {
        /** @var Collection<int, CompetitionMatch> $matches */
        $matches = CompetitionMatch::query()
            ->where('stage_id', $stage->id)
            // Double elimination's three brackets in the order they are
            // played; a group stage's `group-a`, `group-b`… and the
            // one-bracket formats' null fall through to the name — the desk's
            // order (`TournamentDesk`).
            ->orderByRaw("CASE bracket WHEN 'winners' THEN 1 WHEN 'losers' THEN 2 WHEN 'grand_final' THEN 3 ELSE 0 END")
            ->orderBy('bracket')
            ->orderBy('round')
            ->orderBy('position')
            ->get();

        return new BracketData(
            format: $stage->format,
            matches: $this->bracketMatches($competition, $matches),
            connections: MatchConnection::query()
                ->whereIn('source_match_id', $matches->modelKeys())
                ->orderBy('id')
                ->get()
                ->map(fn (MatchConnection $edge): BracketConnectionData => new BracketConnectionData(
                    sourceMatchId: $edge->source_match_id,
                    outcome: $edge->source_outcome,
                    targetMatchId: $edge->target_match_id,
                    targetSlot: $edge->target_slot,
                ))
                ->values()
                ->all(),
        );
    }

    public function detail(Competition $competition, ?Stage $stage): CompetitionDetailData
    {
        /** @var Discipline|null $discipline */
        $discipline = Discipline::query()->whereKey($competition->discipline_id)->first();

        $settings = $stage !== null && $stage->isLeaderboard() ? $stage->leaderboardSettings() : null;

        return new CompetitionDetailData(
            id: $competition->id,
            slug: $competition->slug,
            name: $competition->name,
            status: $competition->status,
            descriptionHtml: $this->markdown($competition->description, $competition->brand_id),
            rulesHtml: $this->markdown($competition->rules, $competition->brand_id),
            disciplineName: $discipline->name ?? '—',
            teamSize: $discipline->team_size ?? 1,
            format: $stage?->format,
            entrants: Entrant::countSlotHolders($competition->brand_id, $competition->id),
            maxEntrants: $competition->max_entrants,
            startsAt: $competition->starts_at?->toIso8601String(),
            signupOpen: $competition->signupIsOpen(),
            resultSubmissionMode: $competition->result_submission_mode,
            proofRequired: $competition->proof_policy === ProofPolicy::Required,
            proofAccepted: $competition->proof_policy->acceptsProof(),
            unit: $settings?->unit,
            heats: $settings?->heats,
            requiredLinkedAccount: $discipline?->requires_linked_provider?->label(),
            decimals: $settings?->decimals,
            grandPrix: $stage === null ? null : GrandPrixDetailData::ofStage($stage),
        );
    }

    /**
     * The stage a public page shows: the one asked for when it belongs to the
     * competition, else the running one — the latest stage that has started.
     * A stage has started when it is drawn, or when it is a leaderboard (which
     * is never drawn) whose predecessor is done; the first stage always counts,
     * so a competition that has not begun shows its first stage.
     */
    public function stageOf(Competition $competition, ?string $stageId = null): ?Stage
    {
        $stages = $this->stagesOf($competition);

        if ($stageId !== null) {
            $asked = $stages->firstWhere('id', $stageId);

            if ($asked instanceof Stage) {
                return $asked;
            }
        }

        return $stages->reverse()->first(fn (Stage $stage): bool => $this->hasStarted($stage, $stages)) ?? $stages->first();
    }

    /**
     * @return Collection<int, Stage>
     */
    private function stagesOf(Competition $competition): Collection
    {
        return Stage::query()
            ->where('competition_id', $competition->id)
            ->orderBy('sequence')
            ->get()
            ->values();
    }

    /**
     * @param  Collection<int, Stage>  $stages
     */
    private function hasStarted(Stage $stage, Collection $stages): bool
    {
        if ($stage->isGenerated() || $stage->sequence === $stages->first()?->sequence) {
            return true;
        }

        $previous = $stages->last(fn (Stage $other): bool => $other->sequence < $stage->sequence);

        return $stage->isLeaderboard() && $previous instanceof Stage && app(StageCompletion::class)->isDone($previous);
    }

    /**
     * @return list<PublicStageData>
     */
    public function publicStages(Competition $competition): array
    {
        $stages = $this->stagesOf($competition);
        $current = $this->stageOf($competition);

        $listed = [];

        foreach ($stages as $stage) {
            $listed[] = new PublicStageData(
                id: $stage->id,
                name: $stage->name,
                format: $stage->format,
                sequence: $stage->sequence,
                current: $stage->id === $current?->id,
                started: $this->hasStarted($stage, $stages),
            );
        }

        return $listed;
    }

    /**
     * The viewer's side of a match: the entrant in one of its slots whose
     * team they are on. Null for anybody else, which is what keeps report,
     * confirm and dispute to "a member of a side" (§10, §11).
     */
    private function ownSide(CompetitionMatch $match, string $userId): ?Entrant
    {
        /** @var Entrant|null */
        return Entrant::query()
            ->whereIn('id', MatchSlot::query()
                ->select('entrant_id')
                ->where('competition_match_id', $match->id)
                ->whereNotNull('entrant_id'))
            ->whereIn('competition_team_id', CompetitionTeamMember::query()
                ->select('competition_team_id')
                ->where('user_id', $userId))
            ->first();
    }

    /**
     * Whether the user is on the roster of an entrant that still plays in
     * the match (registered or checked in) — `ownSide()` without the
     * withdrawn and disqualified, which only the connect details need.
     */
    private function playsInMatch(CompetitionMatch $match, string $userId): bool
    {
        return Entrant::query()
            ->whereIn('id', MatchSlot::query()
                ->select('entrant_id')
                ->where('competition_match_id', $match->id)
                ->whereNotNull('entrant_id'))
            ->whereIn('state', [EntrantState::Registered->value, EntrantState::CheckedIn->value])
            ->whereIn('competition_team_id', CompetitionTeamMember::query()
                ->select('competition_team_id')
                ->where('user_id', $userId))
            ->exists();
    }

    /**
     * Matches of one competition as the pages draw them: sides with team
     * names, scores, and whether an empty slot still waits on an undecided
     * match. Public for the hub's *Nächste Spiele* (§10a), which must name
     * the same opponent the match page does.
     *
     * @param  Collection<int, CompetitionMatch>  $matches
     * @return list<BracketMatchData>
     */
    public function bracketMatches(Competition $competition, Collection $matches): array
    {
        $slots = MatchSlot::query()
            ->whereIn('competition_match_id', $matches->modelKeys())
            ->orderBy('position')
            ->get()
            ->groupBy('competition_match_id');

        $entrants = Entrant::query()
            ->where('competition_id', $competition->id)
            ->whereIn('id', $slots->flatten()->pluck('entrant_id')->filter()->unique())
            ->get()
            ->keyBy('id');

        $teams = $this->teamsOf($entrants);

        // Empty slots still fed by an undecided match, as `match|slot` —
        // `SettlesAMatch::guardEverySideHasArrived()`'s rule, which the desk
        // reads the same way.
        $awaited = MatchConnection::query()
            ->whereIn('target_match_id', $matches->modelKeys())
            ->whereIn('source_match_id', CompetitionMatch::query()
                ->select('id')
                ->where('competition_id', $competition->id)
                ->where('state', '!=', MatchState::Finished->value))
            ->get(['target_match_id', 'target_slot'])
            ->map(fn (MatchConnection $edge): string => $edge->target_match_id.'|'.$edge->target_slot)
            ->flip();

        return array_values($matches->map(fn (CompetitionMatch $match): BracketMatchData => new BracketMatchData(
            id: $match->id,
            bracket: $match->bracket,
            round: $match->round,
            position: $match->position,
            state: $match->state,
            scheduledAt: $match->scheduled_at?->toIso8601String(),
            disputed: $match->isDisputed(),
            sides: array_values(($slots->get($match->id) ?? new Collection)->map(
                function (MatchSlot $slot) use ($match, $entrants, $teams, $awaited): BracketSideData {
                    /** @var Entrant|null $entrant */
                    $entrant = $slot->entrant_id === null ? null : $entrants->get($slot->entrant_id);
                    $teamId = $entrant?->competition_team_id;

                    return new BracketSideData(
                        position: $slot->position,
                        entrantId: $slot->entrant_id,
                        teamId: $teamId,
                        teamName: $teamId === null ? null : ($teams->get($teamId)->name ?? '—'),
                        score: $slot->score,
                        winner: $slot->entrant_id !== null && $slot->entrant_id === $match->winner_entrant_id,
                        awaiting: $slot->entrant_id === null && $awaited->has($match->id.'|'.$slot->position),
                    );
                },
            )->all()),
        ))->all());
    }

    /**
     * @param  Collection<int, Entrant>  $entrants
     * @param  Collection<string, CompetitionTeam>  $teams
     * @return list<DeskStandingData>
     */
    private function standings(Stage $stage, Collection $entrants, Collection $teams): array
    {
        $teamOf = $entrants->keyBy('id');

        $rows = Standing::query()
            ->where('stage_id', $stage->id)
            ->orderBy('group')
            ->orderByRaw('placement IS NULL')
            ->orderBy('placement')
            ->get();

        $marks = GrandPrixAdvancement::marksFor($stage, $rows);
        $entryRounds = $stage->entry_rounds ?? [];

        return array_values($rows
            ->map(function (Standing $row) use ($teamOf, $teams, $marks, $entryRounds): DeskStandingData {
                /** @var Entrant|null $entrant */
                $entrant = $teamOf->get($row->entrant_id);

                return new DeskStandingData(
                    entrantId: $row->entrant_id,
                    teamName: $entrant === null ? '—' : ($teams->get($entrant->competition_team_id)->name ?? '—'),
                    group: $row->group,
                    placement: $row->placement,
                    wins: $row->wins,
                    losses: $row->losses,
                    draws: $row->draws,
                    points: $row->points,
                    tiebreaker: $row->tiebreaker,
                    advance: $marks[$row->entrant_id] ?? null,
                    score: $row->score,
                    joinedRound: isset($entryRounds[$row->entrant_id]) ? (int) $entryRounds[$row->entrant_id] : null,
                );
            })
            ->all());
    }

    /**
     * @param  Collection<int, Entrant>  $entrants
     */
    private function competitionViewer(Competition $competition, ?Stage $stage, Collection $entrants, ?string $userId): CompetitionViewerData
    {
        if ($userId === null) {
            return new CompetitionViewerData(
                signedIn: false,
                eligible: false,
                enteredTeamName: null,
                enterableTeams: [],
                interested: false,
                canSubmitScore: false,
            );
        }

        $eligible = EligibleRegistration::userMayEnter($competition->brand_id, $competition->event_id, $userId);

        $myTeamIds = CompetitionTeamMember::query()->where('user_id', $userId)->pluck('competition_team_id');

        /** @var Entrant|null $entered */
        $entered = $entrants->first(fn (Entrant $entrant): bool => $myTeamIds->contains($entrant->competition_team_id)
            && in_array($entrant->state->value, Entrant::slotHoldingStates(), true));

        $enteredTeamName = null;
        $teamInviteCode = null;
        $teamJoinUrl = null;

        if ($entered !== null) {
            /** @var CompetitionTeam|null $enteredTeam */
            $enteredTeam = CompetitionTeam::query()->whereKey($entered->competition_team_id)->first();
            $enteredTeamName = $enteredTeam->name ?? '—';

            // #804: the captain gets the code and the join link right here, the
            // same two things "My tournaments" shows them (MyTournamentsPage).
            $isCaptain = $enteredTeam !== null && CompetitionTeamMember::query()
                ->where('competition_team_id', $enteredTeam->id)
                ->where('user_id', $userId)
                ->where('role', TeamRole::Captain->value)
                ->exists();

            if ($isCaptain) {
                $teamInviteCode = $enteredTeam->invite_code;
                $teamJoinUrl = app(JoinLink::class)->for($competition->brand_id, $enteredTeam->invite_code);
            }
        }

        return new CompetitionViewerData(
            signedIn: true,
            eligible: $eligible,
            enteredTeamName: $enteredTeamName,
            enterableTeams: $eligible && $entered === null && $competition->signupIsOpen()
                ? $this->enterableTeams($competition, $userId, $entrants)
                : [],
            interested: CompetitionInterest::query()
                ->where('competition_id', $competition->id)
                ->where('user_id', $userId)
                ->exists(),
            canSubmitScore: $stage !== null
                && $stage->isLeaderboard()
                && $competition->status === CompetitionStatus::Running
                && $competition->result_submission_mode === ResultSubmissionMode::Participants
                && $entered !== null
                && $entered->isActive(),
            missingLinkedAccount: $this->missingLinkedAccount($competition, $userId),
            entrantId: $entered !== null && $entered->isActive() ? $entered->id : null,
            unnamedTicketId: $eligible ? null : app(UnnamedTicketOffer::class)->forCompetition($competition, $userId),
            teamInviteCode: $teamInviteCode,
            teamJoinUrl: $teamJoinUrl,
        );
    }

    /**
     * Whether the competition's discipline requires a linked provider (§5.6)
     * that the viewer has not linked. It is a courtesy to the page, which then
     * links to the account settings; the Actions decide again.
     */
    private function missingLinkedAccount(Competition $competition, string $userId): bool
    {
        /** @var Discipline|null $discipline */
        $discipline = Discipline::query()->whereKey($competition->discipline_id)->first();
        $provider = $discipline?->requires_linked_provider;

        return $provider !== null && ! LinkedIdentity::hasLinked($userId, $provider->value);
    }

    /**
     * Teams at this event the viewer captains and that hold no live entry in
     * this competition yet.
     *
     * @param  Collection<int, Entrant>  $entrants
     * @return list<TeamOptionData>
     */
    private function enterableTeams(Competition $competition, string $userId, Collection $entrants): array
    {
        $entered = $entrants
            ->filter(fn (Entrant $entrant): bool => in_array($entrant->state->value, Entrant::slotHoldingStates(), true))
            ->pluck('competition_team_id')
            ->all();

        $captained = CompetitionTeamMember::query()
            ->where('user_id', $userId)
            ->where('role', TeamRole::Captain->value)
            ->pluck('competition_team_id');

        /** @var BaseCollection<string, int> $sizes */
        $sizes = CompetitionTeamMember::query()
            ->whereIn('competition_team_id', $captained)
            ->selectRaw('competition_team_id, count(*) as aggregate')
            ->groupBy('competition_team_id')
            ->pluck('aggregate', 'competition_team_id');

        return array_values(CompetitionTeam::query()
            ->whereIn('id', $captained)
            ->where('event_id', $competition->event_id)
            ->whereNotIn('id', $entered)
            ->orderBy('name')
            ->get()
            ->map(fn (CompetitionTeam $team): TeamOptionData => new TeamOptionData(
                id: $team->id,
                name: $team->name,
                members: (int) ($sizes[$team->id] ?? 0),
            ))
            ->all());
    }

    private function matchViewer(Competition $competition, CompetitionMatch $match, BracketMatchData $data, ?string $userId): MatchViewerData
    {
        $side = $userId === null ? null : $this->ownSide($match, $userId);

        if ($side === null) {
            return new MatchViewerData(
                position: null,
                ownReport: null,
                opposingReport: null,
                canReport: false,
                canConfirm: false,
                canDispute: false,
                canStart: false,
                entrantId: null,
            );
        }

        $position = null;

        foreach ($data->sides as $slot) {
            if ($slot->entrantId === $side->id) {
                $position = $slot->position;
            }
        }

        /** @var Collection<int, MatchResultReport> $reports */
        $reports = MatchPowers::currentClaims(MatchResultReport::query()
            ->where('competition_match_id', $match->id)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(), $data);

        $own = $reports->first(fn (MatchResultReport $report): bool => $report->entrant_id === $side->id);
        $opposing = $reports->first(fn (MatchResultReport $report): bool => $report->entrant_id !== $side->id);

        $server = MatchResultReport::query()
            ->where('competition_match_id', $match->id)
            ->where('source', ReportSource::GameServer->value)
            ->whereNull('superseded_at')
            ->first();

        $powers = MatchPowers::of($competition, $match, $data, $own, $opposing, $server, $position);

        $serverWinnerName = null;

        if ($server?->winner_entrant_id !== null) {
            foreach ($data->sides as $slot) {
                if ($slot->entrantId === $server->winner_entrant_id) {
                    $serverWinnerName = $slot->teamName;
                }
            }
        }

        return new MatchViewerData(
            position: $position,
            ownReport: $own?->normalisedScores(),
            opposingReport: $opposing?->normalisedScores(),
            canReport: $powers->canReport,
            canConfirm: $powers->canConfirm,
            canDispute: $powers->canDispute,
            canStart: $powers->canStart,
            entrantId: $side->id,
            serverReport: $server?->normalisedScores(),
            serverReportConfirmedByYou: $server !== null && $position !== null && ($server->standingConfirmations([$position => $side->id])[$position] ?? null) === $side->id,
            canConfirmServer: $powers->canConfirmServer,
            serverReportWithDesk: $powers->serverWithDesk,
            serverReportWinnerName: $serverWinnerName,
        );
    }

    /**
     * @return list<MatchHistoryRowData>
     */
    private function history(CompetitionMatch $match): array
    {
        /** @var Collection<int, MatchHistoryEntry> $rows */
        $rows = $match->history()->get();

        $payloads = $rows->map(fn (MatchHistoryEntry $row) => $row->payloadData());

        $entrantIds = $payloads->pluck('entrantId')->filter()->unique();

        $teamIds = Entrant::query()->whereIn('id', $entrantIds)->pluck('competition_team_id', 'id');
        $teamNames = CompetitionTeam::query()->whereIn('id', $teamIds->unique())->pluck('name', 'id');

        // A history row keeps the proof id it was filed with; the proof route
        // opens it only while a report of this match still carries it. After
        // a re-report without it, the row would link to a 404.
        $carried = MatchResultReport::query()
            ->where('competition_match_id', $match->id)
            ->whereNotNull('proof_media_id')
            ->pluck('proof_media_id')
            ->flip();

        return array_values($rows->map(function (MatchHistoryEntry $row, int $index) use ($match, $payloads, $teamIds, $teamNames, $carried): MatchHistoryRowData {
            $payload = $payloads[$index];
            $teamId = $payload->entrantId === null ? null : ($teamIds[$payload->entrantId] ?? null);

            return new MatchHistoryRowData(
                kind: $row->kind,
                at: $row->created_at?->toIso8601String(),
                teamName: $teamId === null ? null : ($teamNames[$teamId] ?? null),
                scores: $payload->scores,
                note: $payload->note,
                proofUrl: $row->kind === MatchHistoryKind::Reported && $payload->proofMediaId !== null && $carried->has($payload->proofMediaId)
                    ? route('competition.proofs.show', ['competition' => $match->competition_id, 'media' => $payload->proofMediaId], false)
                    : null,
            );
        })->all());
    }

    /**
     * @param  Collection<int, Entrant>  $entrants
     * @return Collection<string, CompetitionTeam>
     */
    private function teamsOf(Collection $entrants): Collection
    {
        /** @var Collection<string, CompetitionTeam> */
        return CompetitionTeam::query()
            ->whereIn('id', $entrants->pluck('competition_team_id')->unique())
            ->get()
            ->keyBy('id');
    }

    /**
     * Each team's roster as user ULIDs, oldest member first.
     *
     * @param  list<string>|array<int, string>  $teamIds
     * @return array<string, list<string>>
     */
    private function rostersOf(array $teamIds): array
    {
        $rosters = [];

        foreach (CompetitionTeamMember::query()
            ->whereIn('competition_team_id', $teamIds)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get() as $member) {
            $rosters[$member->competition_team_id][] = $member->user_id;
        }

        return $rosters;
    }

    /**
     * The organizer's markdown (§9: description and rules are markdown) as
     * HTML that is safe to bind on a public page: raw HTML in the source is
     * stripped rather than escaped, and `javascript:`/`data:` link targets
     * are dropped — the configuration Compliance's `PolicyMarkdown` uses for
     * the same reason.
     */
    private function markdown(?string $source, string $brandId): ?string
    {
        if ($source === null || trim($source) === '') {
            return null;
        }

        // Keyed by content, so an edit needs no invalidation.
        return app(BrandCache::class)->remember(
            $brandId,
            'markdown:'.hash('xxh128', $source),
            static fn (): string => Str::markdown($source, ['html_input' => 'strip', 'allow_unsafe_links' => false]),
            3600,
        );
    }

    private function eventRef(EventSummary $event): EventRefData
    {
        return new EventRefData(id: $event->event_id, slug: (string) $event->slug, name: (string) $event->name, timezone: $event->timezone);
    }

    private function pollFor(Competition $competition): ?int
    {
        return $competition->status === CompetitionStatus::Running ? self::POLL_SECONDS : null;
    }
}
