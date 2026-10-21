<?php

declare(strict_types=1);

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Admission\Models\Admission;
use Konventix\Competition\Actions\AddTeamMember;
use Konventix\Competition\Actions\CancelCompetition;
use Konventix\Competition\Actions\CreateTeam;
use Konventix\Competition\Actions\DeclineIncompleteEntrant;
use Konventix\Competition\Actions\DisqualifyEntrant;
use Konventix\Competition\Actions\EnterCompetition;
use Konventix\Competition\Actions\FillIncompleteEntrant;
use Konventix\Competition\Actions\FinishCompetition;
use Konventix\Competition\Actions\JoinTeamByCode;
use Konventix\Competition\Actions\LeaveTeam;
use Konventix\Competition\Actions\MoveTeamMember;
use Konventix\Competition\Actions\RemoveTeamMember;
use Konventix\Competition\Actions\UpdateCompetition;
use Konventix\Competition\Actions\WithdrawEntrant;
use Konventix\Competition\Data\CompetitionData;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\WithdrawalReason;
use Konventix\Competition\Exceptions\CompetitionEntryException;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\EntryTicket;
use Konventix\Identity\Models\User;

/**
 * A live entry locks every player's ticket (D-CMP-37, D-CMP-39, ADR-0085):
 * every path onto an entry asks Admission for the lock, every path off it
 * gives it back, and the competition's end releases what is left. The locks
 * asserted are Admission's own rows — the requests travel the real Platform
 * events to Admission's real listeners. Also here: the refusal a locked
 * ticket gives a holder change, seen from this module, and D-CMP-48's
 * database guarantee.
 *
 * Helper names prefixed `entryLock*`: Pest helpers are process-global
 * (`.ai/rules/tests.md`).
 */
function entryLockCompetition(string $eventId, string $slug = 'main-cup', int $teamSize = 2, string $name = 'Main Cup'): Competition
{
    return Competition::factory()->forEvent($eventId)->create([
        'name' => $name,
        'slug' => $slug,
        'discipline_id' => Discipline::factory()->teamSize($teamSize)->create()->getKey(),
    ]);
}

/**
 * Somebody with a ticket of their own; returns [user ULID, admission ULID].
 *
 * @return array{0: string, 1: string}
 */
function entryLockPlayer(string $eventId, string $brandId, ?string $buyerUserId = null): array
{
    $userId = (string) Str::ulid();

    return [$userId, competitionTicket($eventId, $brandId, $userId, $buyerUserId)->id];
}

/**
 * @param  list<string>  $members
 */
function entryLockTeam(string $brandId, string $eventId, string $name, string $captain, array $members = []): CompetitionTeam
{
    $team = app(CreateTeam::class)->handle($brandId, $eventId, $name, $captain);

    foreach ($members as $member) {
        app(JoinTeamByCode::class)->handle($brandId, (string) $team->refresh()->invite_code, $member);
    }

    return $team->refresh();
}

it('locks every player\'s ticket under the entry when a team enters, and names the tournament on the lock', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $competition = entryLockCompetition($eventId);

    [$captain, $captainTicket] = entryLockPlayer($eventId, $brand->id);
    [$mate, $mateTicket] = entryLockPlayer($eventId, $brand->id);
    $team = entryLockTeam($brand->id, $eventId, 'Zwei', $captain, [$mate]);

    // A team that has entered nothing locks nothing yet.
    expect(competitionLocks())->toBe([]);

    $entrant = app(EnterCompetition::class)->handle($competition, $team);

    expect(competitionLocks())->toEqualCanonicalizing([
        ['admission' => $captainTicket, 'entrant' => $entrant->id],
        ['admission' => $mateTicket, 'entrant' => $entrant->id],
    ])
        ->and(EntryTicket::withoutBrandScope()->where('entrant_id', $entrant->id)->pluck('admission_id', 'user_id')->all())
        ->toEqual([$captain => $captainTicket, $mate => $mateTicket]);

    $lock = DB::table('admission_locks')->where('admission_id', $captainTicket)->first();

    expect($lock->origin_module)->toBe('competition')
        ->and($lock->reason)->toBe('competition_entry')
        ->and($lock->label)->toBe('the entry to “Main Cup”');
});

it('words the lock in the brand\'s language, whoever asked', function (): void {
    $brand = $this->withBrand();
    $brand->forceFill(['locale' => 'de'])->save();
    $eventId = (string) Str::ulid();
    $competition = entryLockCompetition($eventId, teamSize: 1, name: 'CS2 5on5');

    [$player, $ticket] = entryLockPlayer($eventId, $brand->id);
    app()->setLocale('en');

    app(EnterCompetition::class)->handle($competition, entryLockTeam($brand->id, $eventId, 'Solo', $player));

    expect(DB::table('admission_locks')->where('admission_id', $ticket)->value('label'))->toBe('die Anmeldung zu „CS2 5on5“');
});

it('locks a joiner\'s ticket under every live entry of the team, by code and at the desk', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $main = entryLockCompetition($eventId, 'main-cup', 3);
    $side = entryLockCompetition($eventId, 'side-cup', 3);

    [$captain] = entryLockPlayer($eventId, $brand->id);
    $team = entryLockTeam($brand->id, $eventId, 'Drei', $captain);
    $mainEntry = app(EnterCompetition::class)->handle($main, $team);
    $sideEntry = app(EnterCompetition::class)->handle($side, $team->refresh());

    [$joiner, $joinerTicket] = entryLockPlayer($eventId, $brand->id);
    app(JoinTeamByCode::class)->handle($brand->id, (string) $team->refresh()->invite_code, $joiner);

    expect(competitionLocks($joinerTicket))->toEqualCanonicalizing([
        ['admission' => $joinerTicket, 'entrant' => $mainEntry->id],
        ['admission' => $joinerTicket, 'entrant' => $sideEntry->id],
    ]);

    [$added, $addedTicket] = entryLockPlayer($eventId, $brand->id);
    app(AddTeamMember::class)->handle($team->refresh(), $added);

    expect(competitionLocks($addedTicket))->toHaveCount(2);
});

it('locks the people the organizer fills an incomplete entry with', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $competition = entryLockCompetition($eventId, teamSize: 2);

    [$captain] = entryLockPlayer($eventId, $brand->id);
    $entrant = app(EnterCompetition::class)->handle($competition, entryLockTeam($brand->id, $eventId, 'Kurz', $captain));

    [$picked, $pickedTicket] = entryLockPlayer($eventId, $brand->id);
    app(FillIncompleteEntrant::class)->handle($entrant, [$picked]);

    expect(competitionLocks($pickedTicket))->toBe([['admission' => $pickedTicket, 'entrant' => $entrant->id]]);
});

it('moves a player\'s lock with them from one team\'s entry to the other\'s', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $main = entryLockCompetition($eventId, 'main-cup', 2);
    $side = entryLockCompetition($eventId, 'side-cup', 2);

    [$alpha] = entryLockPlayer($eventId, $brand->id);
    [$beta] = entryLockPlayer($eventId, $brand->id);
    [$mover, $moverTicket] = entryLockPlayer($eventId, $brand->id);

    $from = entryLockTeam($brand->id, $eventId, 'Von', $alpha, [$mover]);
    $fromEntry = app(EnterCompetition::class)->handle($main, $from);
    $to = entryLockTeam($brand->id, $eventId, 'Nach', $beta);
    $toEntry = app(EnterCompetition::class)->handle($side, $to);

    expect(competitionLocks($moverTicket))->toBe([['admission' => $moverTicket, 'entrant' => $fromEntry->id]]);

    app(MoveTeamMember::class)->handle($from->refresh(), $to->refresh(), $mover);

    expect(competitionLocks($moverTicket))->toBe([['admission' => $moverTicket, 'entrant' => $toEntry->id]])
        ->and(competitionLocks())->toHaveCount(3);
});

it('releases only the leaver\'s lock when somebody leaves or is removed, and keeps the others\'', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $competition = entryLockCompetition($eventId, teamSize: 3);

    [$captain, $captainTicket] = entryLockPlayer($eventId, $brand->id);
    [$leaver, $leaverTicket] = entryLockPlayer($eventId, $brand->id);
    [$removed, $removedTicket] = entryLockPlayer($eventId, $brand->id);
    $team = entryLockTeam($brand->id, $eventId, 'Drei', $captain, [$leaver, $removed]);
    $entrant = app(EnterCompetition::class)->handle($competition, $team);

    app(LeaveTeam::class)->handle($team->refresh(), $leaver);
    app(RemoveTeamMember::class)->handle($team->refresh(), $removed);

    expect(competitionLocks())->toBe([['admission' => $captainTicket, 'entrant' => $entrant->id]])
        ->and(competitionLocks($leaverTicket))->toBe([])
        ->and(competitionLocks($removedTicket))->toBe([])
        ->and(EntryTicket::withoutBrandScope()->where('entrant_id', $entrant->id)->pluck('user_id')->all())->toBe([$captain]);
});

it('releases every lock of an entry that leaves the field, whichever way it leaves', function (Closure $leave): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $competition = entryLockCompetition($eventId, teamSize: 3);

    [$captain] = entryLockPlayer($eventId, $brand->id);
    [$mate] = entryLockPlayer($eventId, $brand->id);
    $entrant = app(EnterCompetition::class)->handle($competition, entryLockTeam($brand->id, $eventId, 'Zwei von drei', $captain, [$mate]));

    expect(competitionLocks())->toHaveCount(2);

    $leave($entrant);

    expect(competitionLocks())->toBe([])
        ->and(EntryTicket::withoutBrandScope()->where('entrant_id', $entrant->id)->exists())->toBeFalse();
})->with([
    'the captain withdraws' => [fn (Entrant $entrant) => app(WithdrawEntrant::class)->handle($entrant, WithdrawalReason::CaptainWithdrew)],
    'the organizer withdraws' => [fn (Entrant $entrant) => app(WithdrawEntrant::class)->handle($entrant, WithdrawalReason::OrganizerWithdrew)],
    'a disqualification' => [fn (Entrant $entrant) => app(DisqualifyEntrant::class)->handle($entrant)],
    'a decline at signup close' => [fn (Entrant $entrant) => app(DeclineIncompleteEntrant::class)->handle($entrant)],
]);

it('releases every lock when the competition is cancelled, and when it is finished', function (CompetitionStatus $from, string $action): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $competition = entryLockCompetition($eventId, teamSize: 1);
    $other = entryLockCompetition($eventId, 'side-cup', teamSize: 1);

    [$player, $ticket] = entryLockPlayer($eventId, $brand->id);
    $team = entryLockTeam($brand->id, $eventId, 'Solo', $player);
    app(EnterCompetition::class)->handle($competition, $team);
    $stays = app(EnterCompetition::class)->handle($other, $team->refresh());

    $competition->forceFill(['status' => $from])->save();
    app($action)->handle($competition->refresh());

    // The other tournament's entry still rests on the same ticket.
    expect(competitionLocks($ticket))->toBe([['admission' => $ticket, 'entrant' => $stays->id]])
        ->and(EntryTicket::withoutBrandScope()->where('competition_id', $competition->id)->exists())->toBeFalse();
})->with([
    'cancelled' => [CompetitionStatus::Published, CancelCompetition::class],
    'finished' => [CompetitionStatus::Running, FinishCompetition::class],
]);

it('refreshes the lock\'s wording when the competition is renamed', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $competition = entryLockCompetition($eventId, teamSize: 1);

    [$player, $ticket] = entryLockPlayer($eventId, $brand->id);
    app(EnterCompetition::class)->handle($competition, entryLockTeam($brand->id, $eventId, 'Solo', $player));

    $data = CompetitionData::from([
        ...competitionAdminPayload($eventId, $competition->discipline_id),
        'name' => 'Grand Final Cup',
        'slug' => $competition->slug,
    ]);
    app(UpdateCompetition::class)->handle($competition->refresh(), $data);

    expect(DB::table('admission_locks')->where('admission_id', $ticket)->count())->toBe(1)
        ->and(DB::table('admission_locks')->where('admission_id', $ticket)->value('label'))->toBe('the entry to “Grand Final Cup”');
});

it('refuses to hand on a ticket an entry rests on, and says which tournament holds it', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $competition = entryLockCompetition($eventId, teamSize: 1, name: 'Main Cup');

    // A group booking: the buyer named a friend on the ticket, the friend entered.
    $buyer = User::factory()->create();
    [$player, $ticket] = entryLockPlayer($eventId, $brand->id, (string) $buyer->getKey());
    app(EnterCompetition::class)->handle($competition, entryLockTeam($brand->id, $eventId, 'Solo', $player));

    $this->actingAs($buyer)
        ->from('/my/tickets')
        ->delete("/my/admissions/{$ticket}/holder")
        ->assertRedirect('/my/tickets')
        ->assertSessionHasErrors(['holder' => 'This ticket is locked by the entry to “Main Cup”, so its holder cannot change.']);

    expect(Admission::withoutBrandScope()->whereKey($ticket)->value('holder_user_id'))->toBe($player);
});

it('lets only one of two simultaneous joins of one person into one competition commit (D-CMP-48)', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $competition = entryLockCompetition($eventId, teamSize: 2);

    [$alpha] = entryLockPlayer($eventId, $brand->id);
    [$beta] = entryLockPlayer($eventId, $brand->id);
    [$twice, $twiceTicket] = entryLockPlayer($eventId, $brand->id);

    $first = entryLockTeam($brand->id, $eventId, 'Erste', $alpha);
    $firstEntry = app(EnterCompetition::class)->handle($competition, $first);
    $second = entryLockTeam($brand->id, $eventId, 'Zweite', $beta);
    app(EnterCompetition::class)->handle($competition, $second);

    // The join into the first team committed while the second join was
    // between its read and its write: its roster row is not visible to the
    // read (the other transaction), but its ticket row is in the index.
    $winner = new EntryTicket([
        'competition_id' => $competition->id,
        'entrant_id' => $firstEntry->id,
        'user_id' => $twice,
        'admission_id' => $twiceTicket,
    ]);
    $winner->forceFill(['brand_id' => $brand->id])->save();

    expect(fn () => app(JoinTeamByCode::class)->handle($brand->id, (string) $second->refresh()->invite_code, $twice))
        ->toThrow(CompetitionEntryException::class, 'D-CMP-48');

    // Nothing of the losing join landed: not the member, not a lock.
    expect($second->refresh()->memberUserIds())->toBe([$beta])
        ->and(competitionLocks($twiceTicket))->toBe([]);

    // And the index itself, without any Action in front of it.
    expect(fn () => DB::transaction(function () use ($brand, $competition, $firstEntry, $twice): void {
        $row = new EntryTicket(['competition_id' => $competition->id, 'entrant_id' => $firstEntry->id, 'user_id' => $twice]);
        $row->forceFill(['brand_id' => $brand->id])->save();
    }))->toThrow(UniqueConstraintViolationException::class);
});

it('refuses an entry whose roster carries somebody without a ticket, and locks nothing of it', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $competition = entryLockCompetition($eventId, teamSize: 2);

    [$captain, $captainTicket] = entryLockPlayer($eventId, $brand->id);
    [$mate, $mateTicket] = entryLockPlayer($eventId, $brand->id);
    $team = entryLockTeam($brand->id, $eventId, 'Zwei', $captain, [$mate]);

    // The mate's ticket went before the team entered (no lock to release).
    competitionRevokeTicket(Admission::withoutBrandScope()->findOrFail($mateTicket));

    expect(fn () => app(EnterCompetition::class)->handle($competition, $team->refresh()))
        ->toThrow(CompetitionEntryException::class, 'D-CMP-05');

    expect(competitionLocks())->toBe([])
        ->and(Entrant::withoutBrandScope()->where('competition_id', $competition->id)->exists())->toBeFalse()
        ->and(Admission::withoutBrandScope()->whereKey($captainTicket)->value('holder_user_id'))->toBe($captain);
});
