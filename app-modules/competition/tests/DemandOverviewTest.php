<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Admission\Events\AdmissionIssued;
use Konventix\Competition\Actions\CreateTeam;
use Konventix\Competition\Actions\EnterCompetition;
use Konventix\Competition\Actions\ExpressInterest;
use Konventix\Competition\Actions\JoinTeamByCode;
use Konventix\Competition\Actions\WithdrawEntrant;
use Konventix\Competition\Enums\WithdrawalReason;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Discipline;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;

/**
 * The demand overview of an event and the CSV of a competition's field
 * (D-CMP-45): what the organizers read before the doors open to decide about
 * halls and brackets, behind `competition.view-competitions`.
 *
 * Every row is created BEFORE the admin-host request: such a request
 * resolves no brand and `BrandScope` hardens brand-owned queries to empty
 * (`.ai/rules/tests.md`).
 *
 * Helper names prefixed: Pest helpers are process-global (`.ai/rules/tests.md`).
 */

/**
 * An event with two competitions and entries in each:
 *
 * - **Main Cup** (3 per team, limit 4): "Voll" is complete, "Fast" has two of
 *   three and is incomplete; three people say they would play.
 * - **Duel** (solo, no limit): one entry, by a player who is also on "Voll".
 *
 * @return array{eventId: string, main: Competition, duel: Competition, players: array<string, string>}
 */
function demandWorld(string $brandId, string $eventId): array
{
    competitionPublicEvent($brandId, $eventId);

    $main = Competition::factory()->forEvent($eventId)->create([
        'name' => 'Main Cup',
        'slug' => 'main-cup',
        'max_entrants' => 4,
        'discipline_id' => Discipline::factory()->teamSize(3)->create()->getKey(),
    ]);
    $duel = Competition::factory()->forEvent($eventId)->create([
        'name' => 'Duel',
        'slug' => 'duel',
        'max_entrants' => null,
        'discipline_id' => Discipline::factory()->teamSize(1)->create()->getKey(),
    ]);

    $players = [];

    foreach (['anna', 'ben', 'cora', 'dirk', 'eva', 'finn', 'gina'] as $name) {
        $players[$name] = competitionEligibleUser($eventId, $brandId);
        competitionParticipantName($players[$name], ucfirst($name).' Spieler', $name);
    }

    $voll = app(CreateTeam::class)->handle($brandId, $eventId, 'Voll', $players['anna']);
    app(JoinTeamByCode::class)->handle($brandId, (string) $voll->refresh()->invite_code, $players['ben']);
    app(JoinTeamByCode::class)->handle($brandId, (string) $voll->refresh()->invite_code, $players['cora']);
    app(EnterCompetition::class)->handle($main, $voll->refresh());

    $fast = app(CreateTeam::class)->handle($brandId, $eventId, 'Fast', $players['dirk']);
    app(JoinTeamByCode::class)->handle($brandId, (string) $fast->refresh()->invite_code, $players['eva']);
    app(EnterCompetition::class)->handle($main, $fast->refresh());

    $solo = app(CreateTeam::class)->handle($brandId, $eventId, 'Anna solo', $players['anna']);
    app(EnterCompetition::class)->handle($duel, $solo);

    foreach (['finn', 'gina'] as $name) {
        app(ExpressInterest::class)->handle($main, $players[$name], null);
    }
    app(ExpressInterest::class)->handle($duel, $players['finn'], null);

    return ['eventId' => $eventId, 'main' => $main, 'duel' => $duel, 'players' => $players];
}

it('shows per competition the entries, players, interest, limit and signup close', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionConsoleEvent($brand, 'SXLan 2026');
    $world = demandWorld($brand->id, $eventId);
    $world['main']->forceFill(['signup_closes_at' => now()->addWeek()])->save();
    [, $admin] = competitionOperator(['platform.access-admin', 'competition.view-competitions']);

    $this->actingAs($admin)
        ->get("http://admin.tournaments.test/admin/events/{$eventId}/competition-demand")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/competitions/Demand')
            ->where('event.name', 'SXLan 2026')
            ->has('competitions', 2)
            ->where('competitions', fn ($rows) => collect($rows)->map(fn ($row) => [
                'name' => $row['name'],
                'complete' => $row['entriesComplete'],
                'incomplete' => $row['entriesIncomplete'],
                'players' => $row['players'],
                'interested' => $row['interested'],
                'max' => $row['maxEntrants'],
                'utilisation' => $row['utilisation'],
                'closes' => $row['signupClosesAt'] !== null,
            ])->sortBy('name')->values()->all() === [
                ['name' => 'Duel', 'complete' => 1, 'incomplete' => 0, 'players' => 1, 'interested' => 1, 'max' => null, 'utilisation' => null, 'closes' => true],
                // Voll (3) + Fast (2): five people; two of four slots are taken by complete or short entries alike.
                ['name' => 'Main Cup', 'complete' => 1, 'incomplete' => 1, 'players' => 5, 'interested' => 2, 'max' => 4, 'utilisation' => 50, 'closes' => true],
            ])
            // Anna plays two competitions and counts once; Finn is interested in both and counts once.
            ->where('totals.players', 5)
            ->where('totals.interested', 2));
});

it('is behind view-competitions, 404s an event it does not know and the module-off brand', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionConsoleEvent($brand);
    [, $viewer] = competitionOperator(['platform.access-admin', 'competition.view-competitions']);
    [, $nobody] = competitionOperator(['platform.access-admin']);

    $this->actingAs($nobody)
        ->get("http://admin.tournaments.test/admin/events/{$eventId}/competition-demand")
        ->assertForbidden();
    $this->app->forgetScopedInstances();

    $this->actingAs($viewer)
        ->get('http://admin.tournaments.test/admin/events/'.Str::ulid().'/competition-demand')
        ->assertNotFound();
    $this->app->forgetScopedInstances();

    // A brand in scope that runs no tournaments: the console's module-off page, a 404.
    Feature::for($brand)->deactivate(app(ModuleGate::class)->featureName('competition'));

    $this->actingAs($viewer)
        ->get("http://admin.tournaments.test/admin/events/{$eventId}/competition-demand")
        ->assertNotFound();
});

it('exports the field of one competition as a CSV, captain first, with handles and ticket references', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionConsoleEvent($brand, 'SXLan 2026');
    $world = demandWorld($brand->id, $eventId);

    // Anna's ticket carries the short reference a guest reads out at a desk:
    // her helper-made one goes, and this one arrives the sanctioned way.
    DB::table('competition_admission_presence')->where('holder_user_id', $world['players']['anna'])->delete();
    event(new AdmissionIssued(
        admissionId: (string) Str::ulid(),
        registrationId: (string) Str::ulid(),
        eventId: $eventId,
        brandId: $brand->id,
        role: 'attendee',
        holderUserId: $world['players']['anna'],
        issuedAt: now()->toIso8601String(),
        ticketReference: 'ANNA-0001',
    ));

    // A team that left the field is not in the file.
    $gone = app(CreateTeam::class)->handle($brand->id, $eventId, 'Weg', $world['players']['gina']);
    $leftEntrant = app(EnterCompetition::class)->handle($world['main'], $gone);
    app(WithdrawEntrant::class)->handle($leftEntrant, WithdrawalReason::OrganizerWithdrew);

    [, $admin] = competitionOperator(['platform.access-admin', 'competition.view-competitions']);

    $response = $this->actingAs($admin)
        ->get('http://admin.tournaments.test/admin/competitions/'.$world['main']->getKey().'/entrants/export')
        ->assertOk()
        ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');

    expect($response->headers->get('Content-Disposition'))->toContain('entrants-main-cup.csv');

    $body = $response->streamedContent();

    // German Excel: a UTF-8 byte order mark and `;`.
    expect($body)->toStartWith("\xEF\xBB\xBF");

    $rows = array_map(fn (string $line): array => str_getcsv($line, ';', escape: '\\'), array_filter(explode("\n", substr($body, 3))));

    expect($rows)->toHaveCount(1 + 5)
        ->and($rows[0])->toBe(['Team', 'Entry', 'Role', 'Name', 'Username', 'Ticket'])
        ->and($rows[1])->toBe(['Voll', 'registered', 'captain', 'Anna Spieler', 'anna', 'ANNA-0001'])
        ->and(array_column(array_slice($rows, 1, 3), 3))->toBe(['Anna Spieler', 'Ben Spieler', 'Cora Spieler'])
        ->and($rows[4][0])->toBe('Fast')
        ->and($rows[4][1])->toBe('incomplete')
        // Dirk's ticket was issued by the helper with a reference of its own; every cell is filled or empty, never a ULID.
        ->and(collect($rows)->flatten()->contains('Weg'))->toBeFalse();

    // The export is in the audit trail, with its size and no row.
    $audit = DB::table('audit_log_entries')->where('action', 'competition.entrants.exported')->first();

    expect($audit)->not->toBeNull()
        ->and($audit->subject_id)->toBe((string) $world['main']->getKey())
        ->and(json_decode((string) $audit->context, true)['rows'])->toBe(5);
});

it('leaves the ticket cell empty for an admission projected before the reference was kept', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionConsoleEvent($brand);
    competitionPublicEvent($brand->id, $eventId);
    $competition = Competition::factory()->forEvent($eventId)->create([
        'slug' => 'solo',
        'discipline_id' => Discipline::factory()->teamSize(1)->create()->getKey(),
    ]);

    $player = competitionEligibleUser($eventId, $brand->id);
    competitionParticipantName($player, 'Alt Anton', 'anton');
    DB::table('competition_admission_presence')->where('holder_user_id', $player)->update(['ticket_reference' => null]);

    app(EnterCompetition::class)->handle($competition, app(CreateTeam::class)->handle($brand->id, $eventId, 'Anton', $player));

    [, $admin] = competitionOperator(['platform.access-admin', 'competition.view-competitions']);

    $body = $this->actingAs($admin)
        ->get('http://admin.tournaments.test/admin/competitions/'.$competition->getKey().'/entrants/export')
        ->assertOk()
        ->streamedContent();

    $rows = array_map(fn (string $line): array => str_getcsv($line, ';', escape: '\\'), array_filter(explode("\n", substr($body, 3))));

    expect($rows[1])->toBe(['Anton', 'registered', 'captain', 'Alt Anton', 'anton', '']);
});

it('refuses the export without view-competitions and records nothing', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionConsoleEvent($brand);
    $competition = Competition::factory()->forEvent($eventId)->create();
    [, $nobody] = competitionOperator(['platform.access-admin']);

    $this->actingAs($nobody)
        ->get('http://admin.tournaments.test/admin/competitions/'.$competition->getKey().'/entrants/export')
        ->assertForbidden();

    expect(DB::table('audit_log_entries')->where('action', 'competition.entrants.exported')->exists())->toBeFalse();

    $this->app->forgetScopedInstances();

    [, $viewer] = competitionOperator(['platform.access-admin', 'competition.view-competitions']);

    $this->actingAs($viewer)
        ->get('http://admin.tournaments.test/admin/competitions/'.Str::ulid().'/entrants/export')
        ->assertNotFound();
});
