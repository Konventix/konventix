<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Konventix\Competition\Actions\CheckInEntrant;
use Konventix\Competition\Actions\CreateTeam;
use Konventix\Competition\Actions\EnterCompetition;
use Konventix\Competition\Actions\ExpressInterest;
use Konventix\Competition\Actions\JoinTeamByCode;
use Konventix\Competition\Actions\LeaveTeam;
use Konventix\Competition\Actions\RegenerateInviteCode;
use Konventix\Competition\Actions\WithdrawEntrant;
use Konventix\Competition\Actions\WithdrawInterest;
use Konventix\Competition\Enums\CheckInMode;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Enums\WithdrawalReason;
use Konventix\Competition\Exceptions\CompetitionEntryException;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionInterest;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Entrant;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;

/**
 * ADR-0015 step 4 (addendum R23, R24): the team and entry writes a
 * participant makes authorize on membership — a stranger, a member and the
 * captain each get what §5 and §11 give them — and the three writes the
 * console shares (code, withdrawal, check-in) also take the console path.
 * Helpers prefixed `compTeamsAuth` (Pest helpers are process-global).
 *
 * @return array{eventId: string, competition: Competition, captain: User, member: User, stranger: User, team: CompetitionTeam, entrant: Entrant}
 */
function compTeamsAuthWorld(Brand $brand): array
{
    $brandId = (string) $brand->getKey();
    $eventId = competitionPublicEvent($brandId);
    $competition = Competition::factory()->create([
        'discipline_id' => Discipline::factory()->teamSize(2)->create()->getKey(),
        'event_id' => $eventId,
        'check_in_mode' => CheckInMode::SelfService,
        'starts_at' => now()->addMinutes(30),
        'check_in_opens_minutes_before' => 60,
    ]);
    $captain = User::factory()->create();
    $member = User::factory()->create();
    $stranger = User::factory()->create();

    foreach ([$captain, $member, $stranger] as $user) {
        competitionEligibleUser($eventId, $brandId, (string) $user->getKey());
    }

    $team = app(CreateTeam::class)->handle($brandId, $eventId, 'Die Kellerkinder', (string) $captain->getKey());
    app(JoinTeamByCode::class)->handle($brandId, $team->refresh()->invite_code, (string) $member->getKey());
    $entrant = app(EnterCompetition::class)->handle($competition, $team->refresh());

    return [
        'eventId' => $eventId,
        'competition' => $competition,
        'captain' => $captain,
        'member' => $member,
        'stranger' => $stranger,
        'team' => $team->refresh(),
        'entrant' => $entrant->refresh(),
    ];
}

it('refuses each participant team Action to a person it does not belong to, audited and logged, and writes nothing', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $world = compTeamsAuthWorld($brand);
    $brandId = (string) $brand->getKey();
    $code = $world['team']->invite_code;

    foreach ([
        [CreateTeam::class, [$brandId, $world['eventId'], 'Fremd', (string) $world['stranger']->getKey()]],
        [JoinTeamByCode::class, [$brandId, $code, (string) $world['stranger']->getKey()]],
        [LeaveTeam::class, [$world['team'], (string) $world['member']->getKey()]],
        [EnterCompetition::class, [$world['competition'], $world['team'], []]],
        [ExpressInterest::class, [$world['competition'], (string) $world['stranger']->getKey(), null]],
        [WithdrawInterest::class, [$world['competition'], (string) $world['stranger']->getKey()]],
        [RegenerateInviteCode::class, [$world['team']]],
        [WithdrawEntrant::class, [$world['entrant'], WithdrawalReason::CaptainWithdrew]],
        [CheckInEntrant::class, [$world['entrant'], (string) $world['captain']->getKey()]],
    ] as [$action, $arguments]) {
        competitionAssertDenied($action, ...$arguments);
    }

    expect(CompetitionTeam::query()->where('name', 'Fremd')->exists())->toBeFalse()
        ->and($world['team']->refresh()->invite_code)->toBe($code)
        ->and($world['team']->memberUserIds())->toHaveCount(2)
        ->and($world['entrant']->refresh()->state)->toBe(EntrantState::Registered)
        ->and(CompetitionInterest::query()->exists())->toBeFalse();
});

it('lets each person do what §5 gives them, through the dispatcher', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $world = compTeamsAuthWorld($brand);
    $brandId = (string) $brand->getKey();
    $dispatcher = app(ActionDispatcher::class);
    $fourth = User::factory()->create();
    competitionEligibleUser($world['eventId'], $brandId, (string) $fourth->getKey());

    $this->actingAs($world['stranger']);
    $interest = $dispatcher->dispatch(ExpressInterest::class, $world['competition'], (string) $world['stranger']->getKey(), 'Suche Team');
    expect($interest)->toBeInstanceOf(CompetitionInterest::class);
    $dispatcher->dispatch(WithdrawInterest::class, $world['competition'], (string) $world['stranger']->getKey());
    expect(CompetitionInterest::query()->exists())->toBeFalse();

    $own = $dispatcher->dispatch(CreateTeam::class, $brandId, $world['eventId'], 'Neu', (string) $world['stranger']->getKey());
    expect($own->isCaptain((string) $world['stranger']->getKey()))->toBeTrue();
    $entry = $dispatcher->dispatch(EnterCompetition::class, $world['competition'], $own->refresh(), []);
    expect($entry->state)->toBe(EntrantState::Incomplete);

    $this->actingAs($fourth);
    $dispatcher->dispatch(JoinTeamByCode::class, $brandId, strtolower($own->refresh()->invite_code), (string) $fourth->getKey());
    expect($own->hasMember((string) $fourth->getKey()))->toBeTrue();

    $this->actingAs($world['captain']);
    $before = $world['team']->invite_code;
    $after = $dispatcher->dispatch(RegenerateInviteCode::class, $world['team']);
    expect($after)->not->toBe($before);
    $checkedIn = $dispatcher->dispatch(CheckInEntrant::class, $world['entrant'], (string) $world['captain']->getKey());
    expect($checkedIn->state)->toBe(EntrantState::CheckedIn);

    $this->actingAs($world['member']);
    $dispatcher->dispatch(LeaveTeam::class, $world['team'], (string) $world['member']->getKey());
    expect($world['team']->hasMember((string) $world['member']->getKey()))->toBeFalse();

    $this->actingAs($world['captain']);
    $withdrawn = $dispatcher->dispatch(WithdrawEntrant::class, $world['entrant']->refresh(), WithdrawalReason::CaptainWithdrew);
    expect($withdrawn->state)->toBe(EntrantState::Withdrawn);
});

it('refuses a member the captain-only writes, a captain a reason that is not theirs, and keeps the self check-in refusal a business one', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $world = compTeamsAuthWorld($brand);
    $dispatcher = app(ActionDispatcher::class);

    $this->actingAs($world['member']);
    expect(fn () => $dispatcher->dispatch(RegenerateInviteCode::class, $world['team']))->toThrow(AuthorizationDenied::class)
        ->and(fn () => $dispatcher->dispatch(WithdrawEntrant::class, $world['entrant'], WithdrawalReason::CaptainWithdrew))->toThrow(AuthorizationDenied::class)
        ->and(fn () => $dispatcher->dispatch(EnterCompetition::class, $world['competition'], $world['team'], []))->toThrow(AuthorizationDenied::class)
        // A member is on the team, so the self-service path reaches the
        // Action, which refuses a non-captain with its own sentence (§6).
        ->and(fn () => $dispatcher->dispatch(CheckInEntrant::class, $world['entrant'], (string) $world['member']->getKey()))->toThrow(CompetitionEntryException::class);

    $this->actingAs($world['captain']);
    expect(fn () => $dispatcher->dispatch(WithdrawEntrant::class, $world['entrant'], WithdrawalReason::OrganizerWithdrew))->toThrow(AuthorizationDenied::class)
        ->and(fn () => $dispatcher->dispatch(WithdrawEntrant::class, $world['entrant'], WithdrawalReason::Disqualified))->toThrow(AuthorizationDenied::class)
        // The desk path (no self-service user) needs `check-in-entrants`.
        ->and(fn () => $dispatcher->dispatch(CheckInEntrant::class, $world['entrant']))->toThrow(AuthorizationDenied::class);

    expect($world['entrant']->refresh()->state)->toBe(EntrantState::Registered);
});

it('refuses a participant write outside the brand the request runs on', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $world = compTeamsAuthWorld($brand);
    app(BrandContext::class)->forget();

    $this->actingAs($world['captain']);

    expect(fn () => app(ActionDispatcher::class)->dispatch(RegenerateInviteCode::class, $world['team']))->toThrow(AuthorizationDenied::class)
        ->and(fn () => app(ActionDispatcher::class)->dispatch(CheckInEntrant::class, $world['entrant'], (string) $world['captain']->getKey()))->toThrow(AuthorizationDenied::class);
});

it('takes the console path for the code, the withdrawal and the desk check-in', function (): void {
    [$operator, $admin] = competitionOperator(['platform.access-admin', 'competition.view-competitions', 'competition.manage-entrants', 'competition.check-in-entrants']);
    $brand = $this->withBrand(Brand::factory()->for($operator)->create());
    $this->activateModule('competition', $brand);
    $world = compTeamsAuthWorld($brand);
    app(BrandContext::class)->forget();
    competitionConsoleSignIn($operator, $admin);
    $dispatcher = app(ActionDispatcher::class);

    $before = $world['team']->invite_code;
    expect($dispatcher->dispatch(RegenerateInviteCode::class, $world['team']))->not->toBe($before);
    expect($dispatcher->dispatch(CheckInEntrant::class, $world['entrant'])->state)->toBe(EntrantState::CheckedIn);
    expect($dispatcher->dispatch(WithdrawEntrant::class, $world['entrant']->refresh(), WithdrawalReason::OrganizerWithdrew)->state)->toBe(EntrantState::Withdrawn);
});

it('holds the console path to the brand user\'s brand and to the capability', function (): void {
    [$operator] = competitionOperator();
    $a = Brand::factory()->for($operator)->create();
    $b = Brand::factory()->for($operator)->create();
    $this->activateModule('competition', $a);
    $this->activateModule('competition', $b);
    $this->withBrand($b);
    $theirs = compTeamsAuthWorld($b);
    app(BrandContext::class)->forget();
    $user = brandConsoleUser($a, ['platform.access-admin', 'competition.view-competitions', 'competition.manage-entrants']);
    competitionConsoleSignIn($operator, $user, (string) $a->getKey());

    expect(fn () => app(ActionDispatcher::class)->dispatch(RegenerateInviteCode::class, $theirs['team']))->toThrow(ModelNotFoundException::class);

    [, $viewer] = competitionOperator(['platform.access-admin', 'competition.view-competitions'], $operator);
    competitionConsoleSignIn($operator, $viewer);

    expect(fn () => app(ActionDispatcher::class)->dispatch(RegenerateInviteCode::class, $theirs['team']))->toThrow(AuthorizationDenied::class)
        ->and(fn () => app(ActionDispatcher::class)->dispatch(CheckInEntrant::class, $theirs['entrant']))->toThrow(AuthorizationDenied::class);
});
