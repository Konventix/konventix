<?php

declare(strict_types=1);

namespace Konventix\Staffing\Public;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Staffing\Data\CrewMemberData;
use Konventix\Staffing\Data\CrewSectionData;
use Konventix\Staffing\Data\CrewTeamData;
use Konventix\Staffing\Enums\AssignmentState;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\StafferMembership;
use Konventix\Staffing\Models\StafferProfile;

/**
 * The public crew section of an event (#130, design §4.6): its teams and
 * the people holding an accepted assignment on a published, not cancelled
 * shift of each — only those who allow being listed and have a handle
 * (ADR-0064's opt-in, ADR-0065's handles-only rule).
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

    /**
     * Null when the brand has Staffing off or nobody on the event's crew
     * can be listed.
     */
    public function forEvent(string $eventId, string $brandId, CarbonImmutable $now): ?CrewSectionData
    {
        if (! $this->modules->isActiveForBrand('staffing', $brandId)) {
            return null;
        }

        /** @var list<array{name: string, area: ?string, memberCount: int, members: list<array{handle: string, displayName: string, avatarUrl: ?string, windows: list<array{0: int, 1: int}>}>}> $teams */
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
     * handle and the windows of their shifts. An event with nobody to show
     * caches as an empty list — `Cache::remember()` would not keep a null.
     *
     * @return list<array{name: string, area: ?string, memberCount: int, members: list<array{handle: string, displayName: string, avatarUrl: ?string, windows: list<array{0: int, 1: int}>}>}>
     */
    private function build(string $eventId, string $brandId): array
    {
        $rows = Assignment::withoutBrandScope()
            ->join('shifts', 'shifts.id', '=', 'assignments.shift_id')
            ->join('teams', 'teams.id', '=', 'shifts.team_id')
            ->where('assignments.brand_id', $brandId)
            ->where('shifts.brand_id', $brandId)
            ->where('shifts.event_id', $eventId)
            ->where('assignments.state', AssignmentState::Accepted->value)
            ->whereNotNull('shifts.published_at')
            ->whereNull('shifts.cancelled_at')
            ->withCasts(['starts_at' => 'datetime', 'ends_at' => 'datetime'])
            ->get([
                'teams.id as team_id', 'teams.name as team_name', 'teams.area as team_area',
                'assignments.user_id', 'shifts.starts_at', 'shifts.ends_at',
            ]);

        if ($rows->isEmpty()) {
            return [];
        }

        $userIds = $rows->pluck('user_id')->unique()->values()->all();

        $profiles = StafferProfile::query()
            ->whereIn('id', $userIds)
            ->where('listed', true)
            ->whereNotNull('username')
            ->get(['id', 'username', 'display_name'])
            ->keyBy('id');

        $avatars = StafferMembership::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereIn('user_id', $profiles->keys()->all())
            ->pluck('avatar_url', 'user_id');

        $teams = [];

        foreach ($rows as $row) {
            $profile = $profiles->get($row->user_id);
            $teamId = $row->getAttribute('team_id');
            $teamName = $row->getAttribute('team_name');
            $teamArea = $row->getAttribute('team_area');
            $startsAt = $row->getAttribute('starts_at');
            $endsAt = $row->getAttribute('ends_at');

            if ($profile === null || $profile->username === null || ! is_string($teamId) || ! is_string($teamName)
                || ! $startsAt instanceof CarbonInterface || ! $endsAt instanceof CarbonInterface) {
                continue;
            }

            $teams[$teamId] ??= ['name' => $teamName, 'area' => is_string($teamArea) ? $teamArea : null, 'members' => []];
            $teams[$teamId]['members'][$profile->id] ??= [
                'handle' => $profile->username,
                'displayName' => $profile->display_name,
                'avatarUrl' => $avatars->get($profile->id),
                'windows' => [],
            ];
            $teams[$teamId]['members'][$profile->id]['windows'][] = [$startsAt->getTimestamp(), $endsAt->getTimestamp()];
        }

        $teams = array_values($teams);
        usort($teams, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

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
