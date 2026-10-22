<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Enums\TeamRole;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\EntryTicket;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;

/**
 * `competition:lock-entry-tickets` (D-CMP-39, ADR-0085, docs/operations.md):
 * the backfill for entries made before the ticket lock. It locks every
 * player's valid ticket of every live entry, counts the players who hold
 * none without removing them, leaves finished competitions alone and can run
 * twice.
 *
 * The entries are written the way a pre-0.34.0 signup left them — team,
 * roster and entrant rows and no lock — so the command is the only thing
 * that locks them. Helper names prefixed `lockBackfill*` (`.ai/rules/tests.md`).
 */

/**
 * @param  list<string>  $members  the first one captains
 */
function lockBackfillEntry(Competition $competition, string $name, array $members, EntrantState $state = EntrantState::Registered): Entrant
{
    $team = CompetitionTeam::factory()->forEvent($competition->event_id)->create(['name' => $name]);

    foreach ($members as $index => $userId) {
        $member = new CompetitionTeamMember([
            'competition_team_id' => $team->id,
            'user_id' => $userId,
            'role' => $index === 0 ? TeamRole::Captain : TeamRole::Member,
        ]);
        $member->forceFill(['brand_id' => $team->brand_id])->save();
    }

    return Entrant::factory()->create([
        'competition_id' => $competition->id,
        'competition_team_id' => $team->id,
        'state' => $state,
    ]);
}

it('locks the tickets of live entries made before the lock, counts who holds none, and can run again', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $eventId = (string) Str::ulid();

    $competition = Competition::factory()->forEvent($eventId)->create([
        'discipline_id' => Discipline::factory()->teamSize(2)->create()->getKey(),
    ]);
    $finished = Competition::factory()->forEvent($eventId)->status(CompetitionStatus::Finished)->create([
        'slug' => 'over',
        'discipline_id' => Discipline::factory()->teamSize(1)->create()->getKey(),
    ]);

    $captain = (string) Str::ulid();
    $mate = (string) Str::ulid();
    $ticketless = (string) Str::ulid();
    $captainTicket = competitionTicket($eventId, $brand->id, $captain);
    $mateTicket = competitionTicket($eventId, $brand->id, $mate);

    $entrant = lockBackfillEntry($competition, 'Alt', [$captain, $mate]);
    $short = lockBackfillEntry($competition, 'Ohne', [$ticketless], EntrantState::Incomplete);
    lockBackfillEntry($competition, 'Weg', [(string) Str::ulid()], EntrantState::Withdrawn);
    lockBackfillEntry($finished, 'Vorbei', [$captain]);

    expect(competitionLocks())->toBe([]);

    $this->artisan('competition:lock-entry-tickets')
        ->expectsOutputToContain('Locked 2 ticket(s); 1 player(s) without a valid ticket, 0 on two entries of one competition.')
        ->assertSuccessful();

    expect(competitionLocks())->toEqualCanonicalizing([
        ['admission' => $captainTicket->id, 'entrant' => $entrant->id],
        ['admission' => $mateTicket->id, 'entrant' => $entrant->id],
    ])
        // Nobody is taken out by the backfill: the ticketless entry stands.
        ->and($short->refresh()->state)->toBe(EntrantState::Incomplete)
        ->and(EntryTicket::withoutBrandScope()->count())->toBe(2);

    $this->artisan('competition:lock-entry-tickets')->assertSuccessful();

    expect(competitionLocks())->toHaveCount(2)
        ->and(EntryTicket::withoutBrandScope()->count())->toBe(2);
});

it('skips a brand that does not run tournaments', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $competition = Competition::factory()->forEvent($eventId)->create([
        'discipline_id' => Discipline::factory()->teamSize(1)->create()->getKey(),
    ]);

    $player = (string) Str::ulid();
    competitionTicket($eventId, $brand->id, $player);
    lockBackfillEntry($competition, 'Solo', [$player]);

    Feature::for($brand)->deactivate(app(ModuleGate::class)->featureName('competition'));

    $this->artisan('competition:lock-entry-tickets')->assertSuccessful();

    expect(competitionLocks())->toBe([]);
});
