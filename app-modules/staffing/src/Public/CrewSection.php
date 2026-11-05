<?php

declare(strict_types=1);

namespace Konventix\Staffing\Public;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Staffing\Data\CrewMemberData;
use Konventix\Staffing\Data\CrewSectionData;
use Konventix\Staffing\Data\CrewTeamData;
use Konventix\Staffing\Enums\AssignmentState;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\CrewMember;
use Konventix\Staffing\Models\StafferMembership;
use Konventix\Staffing\Models\StafferProfile;

/**
 * The public crew section of an event (#130, design §4.6, #661): its teams and
 * the people in each, as the crew list has them, and the crew in no team — only
 * those who allow being listed and have a handle (ADR-0064's opt-in, ADR-0065's
 * handles-only rule). The function a person has in a team is not shown.
 *
 * The page is public and hot, so the member lists are cached per event for
 * a minute and `ForgetCrewSectionCache` drops the entry whenever a roster
 * or profile change could alter it. What is cached are the members with
 * their shift windows, not the "on duty" marker: that one is worked out
 * per request from the windows, so it flips on time.
 */
final class CrewSection
{
    /** How many people a team card shows; the rest are counted. */
    public const int MEMBERS_PER_TEAM = 12;

    private const int TTL_SECONDS = 60;

    public function __construct(private readonly ModuleGate $modules) {}

    public static function cacheKey(string $brandId, string $eventId): string
    {
        return "staffing.crew.{$brandId}.{$eventId}";
    }

    public static function forget(string $brandId, string $eventId): void
    {
        Cache::forget(self::cacheKey($brandId, $eventId));
    }

    /**
     * Null when the brand has Staffing off or nobody on the event's crew
     * can be listed.
     */
    public function forEvent(string $eventId, string $brandId, CarbonImmutable $now): ?CrewSectionData
    {
        if (! $this->modules->isActiveForBrand('staffing', $brandId)) {
            return null;
        }

        /** @var list<array{name: ?string, area: ?string, memberCount: int, members: list<array{handle: string, displayName: string, avatarUrl: ?string, windows: list<array{0: int, 1: int}>}>}> $teams */
        $teams = Cache::remember(
            self::cacheKey($brandId, $eventId),
            self::TTL_SECONDS,
            fn (): array => $this->build($eventId, $brandId),
        );

        if ($teams === []) {
            return null;
        }

        $instant = $now->getTimestamp();

        return new CrewSectionData(array_map(
            static fn (array $team): CrewTeamData => new CrewTeamData(
                name: $team['name'],
                area: $team['area'],
                memberCount: $team['memberCount'],
                members: array_map(
                    static fn (array $member): CrewMemberData => new CrewMemberData(
                        handle: $member['handle'],
                        displayName: $member['displayName'],
                        avatarUrl: $member['avatarUrl'],
                        onDutyNow: array_any($member['windows'], static fn (array $window): bool => $window[0] <= $instant && $instant < $window[1]),
                    ),
                    $team['members'],
                ),
            ),
            $teams,
        ));
    }

    /**
     * The cacheable half: teams by name, each with its listable members by
     * handle and the windows of their shifts, then the crew in no team, which
     * a small event with no teams and shifts is made of. An event with nobody
     * to show caches as an empty list — `Cache::remember()` would not keep a
     * null.
     *
     * The members of a team are the cells of the crew matrix (#661, D-CRW-04),
     * so a person is in a team as the lead put them or as their shift put them.
     * The function the matrix keeps is never read here (decision 3 of #661):
     * what the public sees is who, never what they do. The windows still come
     * from shifts alone, because "on duty" is a fact about a shift.
     *
     * @return list<array{name: ?string, area: ?string, memberCount: int, members: list<array{handle: string, displayName: string, avatarUrl: ?string, windows: list<array{0: int, 1: int}>}>}>
     */
    private function build(string $eventId, string $brandId): array
    {
        $cells = DB::table('crew_team_memberships as cell')
            ->join('crew_members as member', 'member.id', '=', 'cell.crew_member_id')
            ->join('teams', 'teams.id', '=', 'cell.team_id')
            ->where('member.brand_id', $brandId)
            ->where('member.event_id', $eventId)
            ->get(['teams.id as team_id', 'teams.name as team_name', 'teams.area as team_area', 'member.user_id']);

        $teamless = CrewMember::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('crew_team_memberships')->whereColumn('crew_team_memberships.crew_member_id', 'crew_members.id'))
            ->pluck('user_id');

        $userIds = $cells->pluck('user_id')->merge($teamless)->unique()->values()->all();

        if ($userIds === []) {
            return [];
        }

        $profiles = StafferProfile::query()
            ->whereIn('id', $userIds)
            ->where('listed', true)
            ->whereNotNull('username')
            ->get(['id', 'username', 'display_name'])
            ->keyBy('id');

        if ($profiles->isEmpty()) {
            return [];
        }

        $avatars = StafferMembership::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereIn('user_id', $profiles->keys()->all())
            ->pluck('avatar_url', 'user_id');

        $shifts = Assignment::withoutBrandScope()
            ->join('shifts', 'shifts.id', '=', 'assignments.shift_id')
            ->where('assignments.brand_id', $brandId)
            ->where('shifts.brand_id', $brandId)
            ->where('shifts.event_id', $eventId)
            ->whereIn('assignments.user_id', $profiles->keys()->all())
            ->where('assignments.state', AssignmentState::Accepted->value)
            ->whereNotNull('shifts.published_at')
            ->whereNull('shifts.cancelled_at')
            ->withCasts(['starts_at' => 'datetime', 'ends_at' => 'datetime'])
            ->get(['shifts.team_id', 'assignments.user_id', 'shifts.starts_at', 'shifts.ends_at']);

        /** @var array<string, list<array{0: int, 1: int}>> $windows */
        $windows = [];

        foreach ($shifts as $shift) {
            $startsAt = $shift->getAttribute('starts_at');
            $endsAt = $shift->getAttribute('ends_at');

            if ($startsAt instanceof CarbonInterface && $endsAt instanceof CarbonInterface) {
                $windows[$shift->getAttribute('team_id').'|'.$shift->user_id][] = [$startsAt->getTimestamp(), $endsAt->getTimestamp()];
            }
        }

        $member = static fn (StafferProfile $profile, array $windowsOfTeam): array => [
            'handle' => (string) $profile->username,
            'displayName' => $profile->display_name,
            'avatarUrl' => $avatars->get($profile->id),
            'windows' => $windowsOfTeam,
        ];

        $teams = [];

        foreach ($cells as $cell) {
            $profile = $profiles->get($cell->user_id);

            if ($profile === null) {
                continue;
            }

            $teams[$cell->team_id] ??= ['name' => (string) $cell->team_name, 'area' => $cell->team_area === null ? null : (string) $cell->team_area, 'members' => []];
            $teams[$cell->team_id]['members'][$profile->id] = $member($profile, $windows[$cell->team_id.'|'.$profile->id] ?? []);
        }

        $teams = array_values($teams);
        usort($teams, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

        // The crew who are in no team form one group of their own, last.
        $loose = [];

        foreach ($teamless as $userId) {
            $profile = $profiles->get($userId);

            if ($profile !== null) {
                $loose[$profile->id] = $member($profile, []);
            }
        }

        if ($loose !== []) {
            $teams[] = ['name' => null, 'area' => null, 'members' => $loose];
        }

        /** @var list<array{name: ?string, area: ?string, memberCount: int, members: list<array{handle: string, displayName: string, avatarUrl: ?string, windows: list<array{0: int, 1: int}>}>}> */
        return array_map(static function (array $team): array {
            $members = array_values($team['members']);
            usort($members, static fn (array $a, array $b): int => strnatcasecmp($a['handle'], $b['handle']));

            return [
                'name' => $team['name'],
                'area' => $team['area'],
                'memberCount' => count($members),
                'members' => array_slice($members, 0, self::MEMBERS_PER_TEAM),
            ];
        }, $teams);
    }
}
