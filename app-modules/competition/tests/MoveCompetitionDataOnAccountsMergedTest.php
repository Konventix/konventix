<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Competition\Actions\ReportMatchResult;
use Konventix\Competition\Board\BoardCache;
use Konventix\Competition\Data\LeaderboardSettings;
use Konventix\Competition\Data\MatchReportData;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Enums\ReportSource;
use Konventix\Competition\Enums\ResultSubmissionMode;
use Konventix\Competition\Enums\TeamRole;
use Konventix\Competition\Models\AdmissionPresence;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionInterest;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Competition\Models\EligibleRegistration;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\MatchResultReport;
use Konventix\Competition\Models\ScoreEntry;
use Konventix\Competition\Models\Stage;
use Konventix\Identity\Actions\MergeUserAccounts;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;

/**
 * #285 (spec B8): a merge moves the person's team memberships, interests,
 * eligibility, check-in presence, submitted scores and reported results.
 * Same team on both accounts: one membership stays, the captaincy wins.
 */
function competitionMergeInterest(Competition $competition, string $userId, ?string $brandId = null): CompetitionInterest
{
    $interest = new CompetitionInterest(['competition_id' => $competition->getKey(), 'user_id' => $userId]);
    $interest->forceFill(['brand_id' => $brandId ?? $competition->brand_id])->save();

    return $interest;
}

function competitionMergeMember(string $teamId, string $brandId, string $userId, TeamRole $role): CompetitionTeamMember
{
    $member = new CompetitionTeamMember(['competition_team_id' => $teamId, 'user_id' => $userId, 'role' => $role]);
    $member->forceFill(['brand_id' => $brandId])->save();

    return $member;
}

it('moves memberships, interests, eligibility, presence, scores and reports', function (): void {
    $this->withBrand();
    [$competition, , $members] = competitionFieldWithRosters(4, ['result_submission_mode' => ResultSubmissionMode::Participants]);
    $stage = competitionGeneratedStage($competition);
    $match = competitionMatchAt($stage, 1, 1);
    $sides = competitionSidesOf($match);
    $closed = $members[$sides[1]];
    $survivor = (string) Str::ulid();

    app(ReportMatchResult::class)->handle($match, Entrant::query()->findOrFail($sides[1]), new MatchReportData(scores: [1 => 16, 2 => 9]), $closed);

    // The game server's own report has no reporter and no entrant: it is
    // evidence about the match, not about a person, and must not move.
    $serverReport = new MatchResultReport([
        'competition_match_id' => competitionMatchAt($stage, 1, 2)->getKey(),
        'entrant_id' => null,
        'reported_by_user_id' => null,
        'scores' => [1 => 16, 2 => 3],
        'source' => ReportSource::GameServer,
        'confirmed_positions' => [1 => $sides[1]],
    ]);
    $serverReport->forceFill(['brand_id' => $competition->brand_id])->save();

    $board = Competition::factory()->create(['result_submission_mode' => ResultSubmissionMode::Participants]);
    $boardStage = Stage::factory()->leaderboard(new LeaderboardSettings)->create(['competition_id' => $board->getKey()]);
    $score = new ScoreEntry([
        'stage_id' => $boardStage->getKey(),
        'entrant_id' => Entrant::factory()->create(['competition_id' => $board->getKey()])->getKey(),
        'value' => 41.9,
        'submitted_by_user_id' => $closed,
    ]);
    $score->save();

    competitionMergeInterest($board, $closed);
    competitionConfirmedRegistrant($competition->event_id, (string) $competition->brand_id, $closed);
    (new AdmissionPresence)->forceFill([
        'admission_id' => (string) Str::ulid(),
        'brand_id' => $competition->brand_id,
        'event_id' => $competition->event_id,
        'holder_user_id' => $closed,
        'checked_in_at' => now(),
    ])->save();

    // A second brand's rows: the merge runs where BrandScope reads nothing,
    // so only `withoutBrandScope()` finds them.
    $other = Brand::factory()->create();
    $otherBoard = Competition::factory()->create();
    competitionMergeInterest($otherBoard, $closed, (string) $other->getKey());
    $otherEvent = (string) Str::ulid();
    (new EligibleRegistration)->forceFill([
        'registration_id' => (string) Str::ulid(),
        'brand_id' => $other->getKey(),
        'event_id' => $otherEvent,
        'user_id' => $closed,
        'is_confirmed' => true,
    ])->save();
    (new AdmissionPresence)->forceFill([
        'admission_id' => (string) Str::ulid(),
        'brand_id' => $other->getKey(),
        'event_id' => $otherEvent,
        'holder_user_id' => $closed,
        'checked_in_at' => now(),
    ])->save();

    $report = identityMergeDispatch($survivor, $closed);

    expect(CompetitionTeamMember::withoutBrandScope()->where('user_id', $survivor)->value('role'))->toBe(TeamRole::Captain)
        ->and(CompetitionTeamMember::withoutBrandScope()->where('user_id', $closed)->count())->toBe(0)
        ->and(CompetitionInterest::withoutBrandScope()->where('user_id', $survivor)->count())->toBe(2)
        ->and(EligibleRegistration::withoutBrandScope()->where('user_id', $survivor)->count())->toBe(2)
        ->and(AdmissionPresence::withoutBrandScope()->where('holder_user_id', $survivor)->count())->toBe(2)
        ->and($score->refresh()->submitted_by_user_id)->toBe($survivor)
        ->and(MatchResultReport::withoutBrandScope()->where('reported_by_user_id', $survivor)->count())->toBe(1)
        ->and($serverReport->refresh()->reported_by_user_id)->toBeNull()
        ->and($serverReport->entrant_id)->toBeNull()
        ->and($serverReport->confirmed_positions)->toBe([1 => $sides[1]])
        ->and(collect(identityMergeLines($report, 'competition'))->pluck('count', 'what')->all())->toBe([
            'Team memberships' => 1,
            'Tournament interests' => 2,
            'Tournament eligibility' => 2,
            'Tournament check-in presence' => 2,
            'Submitted scores' => 1,
            'Reported match results' => 1,
        ]);
});

it('keeps one membership in a team both accounts belong to and hands the captaincy over', function (): void {
    $this->withBrand();
    [$competition, $field, $members] = competitionFieldWithRosters(1);
    $teamId = (string) $field[0]->competition_team_id;
    $closed = $members[$field[0]->getKey()];
    $survivor = (string) Str::ulid();
    $kept = competitionMergeMember($teamId, (string) $competition->brand_id, $survivor, TeamRole::Member);

    $report = identityMergeDispatch($survivor, $closed);

    expect(CompetitionTeamMember::withoutBrandScope()->where('competition_team_id', $teamId)->pluck('user_id')->all())->toBe([$survivor])
        ->and($kept->refresh()->role)->toBe(TeamRole::Captain)
        ->and(identityMergeLines($report, 'competition', 'conflicts'))->toBe([[
            'module' => 'competition',
            'what' => 'Membership in the same team',
            'resolution' => "Kept the surviving account's membership; the captaincy stays with the person.",
        ]]);
});

it('keeps the survivor interest in a tournament both accounts marked', function (): void {
    $this->withBrand();
    $competition = Competition::factory()->create();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $kept = competitionMergeInterest($competition, $survivor);
    competitionMergeInterest($competition, $closed);

    $report = identityMergeDispatch($survivor, $closed);

    expect(CompetitionInterest::withoutBrandScope()->where('competition_id', $competition->getKey())->pluck('id')->all())->toBe([$kept->getKey()])
        ->and(array_column(identityMergeLines($report, 'competition', 'conflicts'), 'what'))->toBe(['Interest in the same tournament']);
});

it('forgets the board of an event whose roster changed, but not in a preview', function (): void {
    $this->withBrand();
    [$competition, , $members] = competitionFieldWithRosters(1);
    $closed = array_values($members)[0];
    $survivor = User::factory()->create(['email' => 'kept@competitionmerge.test']);
    $closedUser = User::factory()->create(['email' => 'closed@competitionmerge.test']);
    $admin = User::factory()->create();
    CompetitionTeamMember::withoutBrandScope()->where('user_id', $closed)->update(['user_id' => (string) $closedUser->getKey()]);
    $key = BoardCache::key($competition->event_id, 30);
    Cache::put($key, 'warm', 300);

    $report = app(MergeUserAccounts::class)->preview($survivor, 'closed@competitionmerge.test', $admin);

    expect(array_column(identityMergeLines($report, 'competition'), 'what'))->toBe(['Team memberships'])
        ->and(CompetitionTeamMember::withoutBrandScope()->where('user_id', (string) $closedUser->getKey())->count())->toBe(1)
        ->and(Cache::get($key))->toBe('warm');

    identityMergeDispatch((string) $survivor->getKey(), (string) $closedUser->getKey());

    expect(Cache::has($key))->toBeFalse();
});

it('forgets the board only once the merge commits', function (): void {
    $this->withBrand();
    [$competition, , $members] = competitionFieldWithRosters(1);
    $closed = array_values($members)[0];
    $survivor = User::factory()->create();
    $closedUser = User::factory()->create();
    CompetitionTeamMember::withoutBrandScope()->where('user_id', $closed)->update(['user_id' => (string) $closedUser->getKey()]);
    $key = BoardCache::key($competition->event_id, 30);
    Cache::put($key, 'warm', 300);

    DB::transaction(function () use ($survivor, $closedUser, $key): void {
        identityMergeDispatch((string) $survivor->getKey(), (string) $closedUser->getKey());

        expect(Cache::get($key))->toBe('warm');
    });

    expect(Cache::has($key))->toBeFalse();
});

it('changes nothing when the merge is delivered again', function (): void {
    $this->withBrand();
    [, , $members] = competitionFieldWithRosters(1);
    $closed = array_values($members)[0];
    $survivor = (string) Str::ulid();

    identityMergeDispatch($survivor, $closed);

    expect(identityMergeDispatch($survivor, $closed)->toArray())->toBe(['moved' => [], 'conflicts' => []]);
});

it('moves every membership of the closed account with one update and keeps the captaincy of a shared team (#432)', function (): void {
    $this->withBrand();
    [$competition, $field, $members] = competitionFieldWithRosters(3);
    $closed = $members[$field[0]->getKey()];
    $survivor = (string) Str::ulid();
    $sharedTeam = (string) $field[0]->competition_team_id;
    competitionMergeMember($sharedTeam, (string) $competition->brand_id, $survivor, TeamRole::Member);
    foreach ([1, 2] as $i) {
        competitionMergeMember((string) $field[$i]->competition_team_id, (string) $competition->brand_id, $closed, TeamRole::Member);
    }

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        if (str_starts_with($query->sql, 'update "competition_team_members"')) {
            $queries[] = $query->sql;
        }
    });

    $report = identityMergeDispatch($survivor, $closed);

    expect(CompetitionTeamMember::withoutBrandScope()->where('user_id', $closed)->count())->toBe(0)
        ->and(CompetitionTeamMember::withoutBrandScope()->where('user_id', $survivor)->count())->toBe(3)
        ->and(CompetitionTeamMember::withoutBrandScope()->where('competition_team_id', $sharedTeam)->where('user_id', $survivor)->value('role'))->toBe(TeamRole::Captain)
        ->and(collect(identityMergeLines($report, 'competition'))->firstWhere('what', 'Team memberships')['count'])->toBe(2)
        ->and(count(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'set "user_id"'))))->toBe(1);
});

it('reports a survivor who ends up in two live entries of the same tournament, and not a withdrawn one (#432)', function (): void {
    $this->withBrand();
    [$competition, $field, $members] = competitionFieldWithRosters(2);
    $closed = $members[$field[0]->getKey()];
    $survivor = $members[$field[1]->getKey()];

    $report = identityMergeDispatch($survivor, $closed);

    expect(CompetitionTeamMember::withoutBrandScope()->where('user_id', $survivor)->count())->toBe(2)
        ->and(identityMergeLines($report, 'competition', 'conflicts'))->toBe([[
            'module' => 'competition',
            'what' => 'Two teams in the same tournament',
            'resolution' => 'Both entries were kept; an organiser decides which one plays.',
        ]]);

    [, $withdrawnField, $withdrawnMembers] = competitionFieldWithRosters(2);
    $withdrawnField[0]->forceFill(['state' => EntrantState::Withdrawn])->save();
    $second = identityMergeDispatch($withdrawnMembers[$withdrawnField[1]->getKey()], $withdrawnMembers[$withdrawnField[0]->getKey()]);

    expect(identityMergeLines($second, 'competition', 'conflicts'))->toBe([]);
});
