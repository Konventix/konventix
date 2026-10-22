<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Competition\Actions\CheckInEntrant;
use Konventix\Competition\Actions\CreateTeam;
use Konventix\Competition\Actions\EnterCompetition;
use Konventix\Competition\Actions\JoinTeamByCode;
use Konventix\Competition\Actions\LeaveTeam;
use Konventix\Competition\Actions\MoveTeamMember;
use Konventix\Competition\Actions\RenameTeam;
use Konventix\Competition\Actions\UndoCheckIn;
use Konventix\Competition\Actions\WithdrawEntrant;
use Konventix\Competition\Enums\CheckInMode;
use Konventix\Competition\Enums\WithdrawalReason;
use Konventix\Competition\Events\EntrantAnnounced;
use Konventix\Competition\Events\EntrantRegistered;
use Konventix\Competition\Events\EntrantUpdated;
use Konventix\Competition\Exceptions\CompetitionEntryException;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Entrant;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;

/**
 * F3d (D-RES-05): what another module needs to label a seat with a team and
 * a status. `EntrantRegistered` carries the team's name; every change no
 * lifecycle event says — a roster change, a rename, an undone check-in —
 * restates the entry as `EntrantUpdated` after the commit, for every entry
 * of the team that holds a slot; `competition:announce-entrants` restates
 * every entry as the projection-only `EntrantAnnounced`. The first consumer
 * is Resources' seat overlay. Helpers are prefixed `entrantUpdatedTest`.
 */
function entrantUpdatedTestCompetition(string $eventId, int $teamSize = 2): Competition
{
    return Competition::factory()->create([
        'discipline_id' => Discipline::factory()->teamSize($teamSize)->create()->getKey(),
        'event_id' => $eventId,
        'check_in_mode' => CheckInMode::Desk,
        'starts_at' => now()->addHours(2),
    ]);
}

/**
 * @param  list<string>  $userIds
 */
function entrantUpdatedTestTeam(string $brandId, string $eventId, string $name, array $userIds): CompetitionTeam
{
    $team = app(CreateTeam::class)->handle($brandId, $eventId, $name, $userIds[0]);

    foreach (array_slice($userIds, 1) as $userId) {
        app(JoinTeamByCode::class)->handle($brandId, $team->refresh()->invite_code, $userId);
    }

    return $team->refresh();
}

/**
 * @return list<EntrantUpdated>
 */
function entrantUpdatedTestDispatched(): array
{
    return Event::dispatched(EntrantUpdated::class)->map(fn (array $call): EntrantUpdated => $call[0])->values()->all();
}

it('names the team on EntrantRegistered', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $competition = entrantUpdatedTestCompetition($eventId, teamSize: 1);
    $player = competitionEligibleUser($eventId, $brand->id);
    $team = entrantUpdatedTestTeam($brand->id, $eventId, 'Fragzone', [$player]);
    Event::fake([EntrantRegistered::class]);

    $entrant = app(EnterCompetition::class)->handle($competition, $team);

    Event::assertDispatched(EntrantRegistered::class, fn (EntrantRegistered $event): bool => $event->entrantId === $entrant->getKey()
        && $event->teamName === 'Fragzone'
        && $event->memberUserIds === [$player]
        && $event->state === 'registered');
});

it('restates an entry when a member joins with the code and fills the roster', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $competition = entrantUpdatedTestCompetition($eventId);
    $captain = competitionEligibleUser($eventId, $brand->id);
    $mate = competitionEligibleUser($eventId, $brand->id);
    $team = entrantUpdatedTestTeam($brand->id, $eventId, 'Fragzone', [$captain]);
    $entrant = app(EnterCompetition::class)->handle($competition, $team);
    Event::fake([EntrantUpdated::class]);

    app(JoinTeamByCode::class)->handle($brand->id, $team->invite_code, $mate);

    $updates = entrantUpdatedTestDispatched();

    expect($updates)->toHaveCount(1)
        ->and($updates[0]->entrantId)->toBe($entrant->getKey())
        ->and($updates[0]->competitionId)->toBe($competition->getKey())
        ->and($updates[0]->competitionTeamId)->toBe($team->getKey())
        ->and($updates[0]->eventId)->toBe($eventId)
        ->and($updates[0]->brandId)->toBe($brand->id)
        ->and($updates[0]->teamName)->toBe('Fragzone')
        ->and($updates[0]->memberUserIds)->toBe([$captain, $mate])
        // The completeness step ran first: the entry is whole now.
        ->and($updates[0]->state)->toBe('registered');
});

it('restates every live entry of the team when a member leaves, and none that has left the field', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $cup = entrantUpdatedTestCompetition($eventId);
    $side = entrantUpdatedTestCompetition($eventId);
    $gone = entrantUpdatedTestCompetition($eventId);
    [$captain, $mate] = [competitionEligibleUser($eventId, $brand->id), competitionEligibleUser($eventId, $brand->id)];
    $team = entrantUpdatedTestTeam($brand->id, $eventId, 'Fragzone', [$captain, $mate]);
    $inCup = app(EnterCompetition::class)->handle($cup, $team);
    $inSide = app(EnterCompetition::class)->handle($side, $team);
    $withdrawn = app(EnterCompetition::class)->handle($gone, $team);
    app(WithdrawEntrant::class)->handle($withdrawn, WithdrawalReason::OrganizerWithdrew);
    Event::fake([EntrantUpdated::class]);

    app(LeaveTeam::class)->handle($team->refresh(), $mate);

    $updates = collect(entrantUpdatedTestDispatched())->keyBy('entrantId');

    expect($updates->keys()->all())->toEqualCanonicalizing([$inCup->getKey(), $inSide->getKey()])
        ->and($updates[$inCup->getKey()]->memberUserIds)->toBe([$captain])
        ->and($updates[$inCup->getKey()]->state)->toBe('incomplete')
        ->and($updates[$inSide->getKey()]->state)->toBe('incomplete');
});

it('restates both teams of a move at the desk', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $competition = entrantUpdatedTestCompetition($eventId, teamSize: 3);
    [$a, $b, $c] = [competitionEligibleUser($eventId, $brand->id), competitionEligibleUser($eventId, $brand->id), competitionEligibleUser($eventId, $brand->id)];
    $red = entrantUpdatedTestTeam($brand->id, $eventId, 'Rot', [$a, $b]);
    $blue = entrantUpdatedTestTeam($brand->id, $eventId, 'Blau', [$c]);
    $redEntry = app(EnterCompetition::class)->handle($competition, $red);
    $blueEntry = app(EnterCompetition::class)->handle($competition, $blue);
    Event::fake([EntrantUpdated::class]);

    app(MoveTeamMember::class)->handle($red->refresh(), $blue->refresh(), $b);

    $updates = collect(entrantUpdatedTestDispatched())->keyBy('entrantId');

    expect($updates[$redEntry->getKey()]->memberUserIds)->toBe([$a])
        ->and($updates[$blueEntry->getKey()]->memberUserIds)->toBe([$c, $b]);
});

it('restates the team\'s entries under the new name, and nothing for a name left as it was', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $competition = entrantUpdatedTestCompetition($eventId, teamSize: 1);
    $player = competitionEligibleUser($eventId, $brand->id);
    $team = entrantUpdatedTestTeam($brand->id, $eventId, 'Fragzone', [$player]);
    $entrant = app(EnterCompetition::class)->handle($competition, $team);
    Event::fake([EntrantUpdated::class]);

    app(RenameTeam::class)->handle($team, 'Fragzone Ultras');
    app(RenameTeam::class)->handle($team->refresh(), 'Fragzone Ultras');

    $updates = entrantUpdatedTestDispatched();

    expect($updates)->toHaveCount(1)
        ->and($updates[0]->entrantId)->toBe($entrant->getKey())
        ->and($updates[0]->teamName)->toBe('Fragzone Ultras')
        ->and($updates[0]->state)->toBe('registered');
});

it('restates an entry whose check-in the desk undid, as registered', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $competition = entrantUpdatedTestCompetition($eventId, teamSize: 1);
    $player = competitionEligibleUser($eventId, $brand->id);
    $entrant = app(EnterCompetition::class)->handle($competition, entrantUpdatedTestTeam($brand->id, $eventId, 'Solo', [$player]));
    $checked = app(CheckInEntrant::class)->handle($entrant);
    Event::fake([EntrantUpdated::class]);

    app(UndoCheckIn::class)->handle($checked);

    $updates = entrantUpdatedTestDispatched();

    expect($updates)->toHaveCount(1)
        ->and($updates[0]->state)->toBe('registered')
        ->and($updates[0]->memberUserIds)->toBe([$player]);
});

it('announces nothing for a refused join', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $competition = entrantUpdatedTestCompetition($eventId, teamSize: 1);
    $player = competitionEligibleUser($eventId, $brand->id);
    $team = entrantUpdatedTestTeam($brand->id, $eventId, 'Solo', [$player]);
    app(EnterCompetition::class)->handle($competition, $team);
    Event::fake([EntrantUpdated::class]);

    // A second player would take a one-player roster past its bound.
    expect(fn () => app(JoinTeamByCode::class)->handle($brand->id, $team->invite_code, competitionEligibleUser($eventId, $brand->id)))
        ->toThrow(CompetitionEntryException::class);

    Event::assertNotDispatched(EntrantUpdated::class);
});

it('announces every entry of every brand with its team, roster and state for a late read model', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $competition = entrantUpdatedTestCompetition($eventId, teamSize: 1);
    $player = competitionEligibleUser($eventId, $brand->id);
    $standing = app(EnterCompetition::class)->handle($competition, entrantUpdatedTestTeam($brand->id, $eventId, 'Fragzone', [$player]));
    $leaver = competitionEligibleUser($eventId, $brand->id);
    $left = app(EnterCompetition::class)->handle($competition, entrantUpdatedTestTeam($brand->id, $eventId, 'Gone', [$leaver]));
    app(WithdrawEntrant::class)->handle($left, WithdrawalReason::OrganizerWithdrew);

    $other = $this->withBrand(Brand::factory()->create());
    $otherEvent = (string) Str::ulid();
    $otherCompetition = entrantUpdatedTestCompetition($otherEvent, teamSize: 1);
    $otherPlayer = competitionEligibleUser($otherEvent, $other->id);
    $elsewhere = app(EnterCompetition::class)->handle($otherCompetition, entrantUpdatedTestTeam($other->id, $otherEvent, 'Abroad', [$otherPlayer]));

    app(BrandContext::class)->forget();
    Event::fake([EntrantAnnounced::class, EntrantRegistered::class]);

    $this->artisan('competition:announce-entrants', ['--chunk' => 2])
        ->expectsOutputToContain('Announced 3 entrant(s).')
        ->assertSuccessful();

    $announced = Event::dispatched(EntrantAnnounced::class)->map(fn (array $call): EntrantAnnounced => $call[0])->keyBy('entrantId');

    expect($announced->keys()->all())->toEqualCanonicalizing([$standing->getKey(), $left->getKey(), $elsewhere->getKey()])
        ->and($announced[$standing->getKey()])
        ->teamName->toBe('Fragzone')
        ->memberUserIds->toBe([$player])
        ->state->toBe('registered')
        ->eventId->toBe($eventId)
        ->brandId->toBe($brand->id)
        ->and($announced[$left->getKey()]->state)->toBe('withdrawn')
        ->and($announced[$elsewhere->getKey()]->brandId)->toBe($other->id);

    // A backfill, never the lifecycle announcement the metrics count.
    Event::assertNotDispatched(EntrantRegistered::class);
    expect(Entrant::withoutBrandScope()->count())->toBe(3);
});
