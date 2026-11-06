<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Competition\Actions\EnsureStagePlan;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\StageEntrySource;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\EntryTicket;
use Konventix\Competition\Models\Stage;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Mcp\McpToolRegistry;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * The third part of Competition's token API (#687): finish, the edit of a later
 * stage (#681), the entries and an organizer entering a person (#680), over the
 * same Actions as the console. The rules are the Actions', so what is asked here
 * is that the API reaches them and is refused where the console is. Helper names
 * are prefixed `competitionPlanning`.
 */

/**
 * @param  list<string>|null  $permissions
 * @return array{secret: string, brand: Brand, operator: Operator, eventId: string, discipline: Discipline}
 */
function competitionPlanningWorld(?array $permissions = null): array
{
    return competitionApiWorld($permissions ?? ['competition.view-competitions', 'competition.manage-competitions', 'competition.manage-entrants']);
}

/**
 * A running competition with its first stage and an undrawn second one behind it.
 *
 * @return array{0: Competition, 1: Stage, 2: Stage}
 */
function competitionPlanningTwoStages(string $eventId, CompetitionStatus $status = CompetitionStatus::Published): array
{
    $competition = competitionApiDraft($eventId, $status);
    $first = Stage::withoutBrandScope()->where('competition_id', $competition->getKey())->sole();
    $second = Stage::factory()->entrySource(StageEntrySource::PreviousStage)->create(['competition_id' => $competition->getKey(), 'sequence' => 2, 'name' => 'Playoffs']);
    app(EnsureStagePlan::class)->handle($second);
    $first->forceFill(['advance_count' => 4])->save();

    return [$competition, $first->refresh(), $second->refresh()];
}

/** @return array<string, mixed> */
function competitionPlanningStageBody(array $overrides = []): array
{
    return ['name' => 'Grand Final', 'format' => 'double_elimination', 'entrySource' => 'previous_stage', 'advanceCount' => 6, 'settings' => ['best_of' => 3], ...$overrides];
}

/** Everything adding an entry could write or send. */
function competitionPlanningSnapshot(ArrayObject $sent): array
{
    return [
        'entrants' => Entrant::withoutBrandScope()->count(),
        'teams' => CompetitionTeam::withoutBrandScope()->count(),
        'players' => CompetitionTeamMember::withoutBrandScope()->count(),
        'entryTickets' => EntryTicket::withoutBrandScope()->count(),
        'locks' => count(competitionLocks()),
        'audit' => competitionApiAudited(),
        'mails' => $sent->count(),
    ];
}

it('updates a later stage that has not started, with the console\'s rules, and audits it', function (): void {
    ['secret' => $secret, 'eventId' => $eventId] = competitionPlanningWorld();
    [, $first, $second] = competitionPlanningTwoStages($eventId);

    $this->putJson(competitionApiPath("competition-stages/{$second->getKey()}"), competitionPlanningStageBody(), apiHeaders($secret))
        ->assertOk()
        ->assertJsonPath('data.name', 'Grand Final')
        ->assertJsonPath('data.format', 'double_elimination')
        ->assertJsonPath('data.plan.turnaroundMinutes', fn ($minutes): bool => is_int($minutes));

    expect($second->refresh()->name)->toBe('Grand Final')
        ->and($first->refresh()->advance_count)->toBe(6)
        ->and(competitionApiAudited())->toBe(['competition.stage-updated']);
});

it('refuses a stage edit the console refuses: the first stage, a stage that has started, a bad body, and writes nothing', function (): void {
    ['secret' => $secret, 'eventId' => $eventId] = competitionPlanningWorld();
    [, $first, $second] = competitionPlanningTwoStages($eventId);
    $headers = apiHeaders($secret);
    $before = DB::table('competition_stages')->orderBy('id')->get()->toArray();

    $this->putJson(competitionApiPath("competition-stages/{$first->getKey()}"), competitionPlanningStageBody(['entrySource' => 'signup', 'advanceCount' => null]), $headers)->assertStatus(409);
    $this->putJson(competitionApiPath("competition-stages/{$second->getKey()}"), competitionPlanningStageBody(['format' => 'nonsense']), $headers)
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed');

    // Drawn: the stage has started, the edit is final.
    $second->forceFill(['generated_at' => now()])->save();
    $drawn = DB::table('competition_stages')->orderBy('id')->get()->toArray();
    $this->putJson(competitionApiPath("competition-stages/{$second->getKey()}"), competitionPlanningStageBody(), $headers)->assertStatus(409);

    expect(DB::table('competition_stages')->orderBy('id')->get()->toArray())->toEqual($drawn)
        ->and($before)->not->toBeEmpty()
        ->and(competitionApiAudited())->toBe([]);
});

it('refuses a stage edit without manage-competitions, from another brand, and with Competition off', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'eventId' => $eventId, 'operator' => $operator] = competitionPlanningWorld(['competition.view-competitions']);
    [, , $second] = competitionPlanningTwoStages($eventId);
    $other = competitionApiOtherBrand($operator);
    app(BrandContext::class)->set($other['brand']);
    [, , $foreign] = competitionPlanningTwoStages($other['eventId']);
    app(BrandContext::class)->set($brand);
    $headers = apiHeaders($secret);

    $this->putJson(competitionApiPath("competition-stages/{$second->getKey()}"), competitionPlanningStageBody(), $headers)->assertForbidden();
    $this->putJson(competitionApiPath("competition-stages/{$foreign->getKey()}"), competitionPlanningStageBody(), $headers)->assertNotFound();

    expect($second->refresh()->name)->toBe('Playoffs')->and($foreign->refresh()->name)->toBe('Playoffs');
});

it('finishes a running competition, once its last stage is done, audits it and mails nobody', function (): void {
    ['secret' => $secret, 'eventId' => $eventId] = competitionPlanningWorld();
    $running = competitionApiDraft($eventId, CompetitionStatus::Running);
    $sent = competitionApiMessageRecorder();

    $this->postJson(competitionApiPath("competitions/{$running->getKey()}:finish"), [], apiHeaders($secret))
        ->assertOk()->assertJsonPath('data.status', 'finished');

    expect($running->refresh()->status)->toBe(CompetitionStatus::Finished)
        ->and(competitionApiAudited())->toBe(['competition.finished'])
        ->and($sent)->toHaveCount(0);
});

it('refuses a finish from any other state with a 409 that says where it stands, from another brand, and without the capability', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'eventId' => $eventId, 'operator' => $operator] = competitionPlanningWorld();
    $published = competitionApiDraft($eventId, CompetitionStatus::Published, ['slug' => 'pub', 'name' => 'Pub']);
    $running = competitionApiDraft($eventId, CompetitionStatus::Running, ['slug' => 'run', 'name' => 'Run']);
    // A second stage that is not done: a multi-stage competition waits for its last stage.
    Stage::factory()->entrySource(StageEntrySource::PreviousStage)->create(['competition_id' => $running->getKey(), 'sequence' => 2]);
    $other = competitionApiOtherBrand($operator);
    app(BrandContext::class)->set($other['brand']);
    $foreign = competitionApiDraft($other['eventId'], CompetitionStatus::Running, ['slug' => 'foreign', 'name' => 'Foreign']);
    app(BrandContext::class)->set($brand);
    $headers = apiHeaders($secret);

    $this->postJson(competitionApiPath("competitions/{$published->getKey()}:finish"), [], $headers)->assertStatus(409)->assertJsonPath('detail', 'The competition is published; it cannot be finished.');
    $this->postJson(competitionApiPath("competitions/{$running->getKey()}:finish"), [], $headers)->assertStatus(409);
    $this->postJson(competitionApiPath("competitions/{$foreign->getKey()}:finish"), [], $headers)->assertNotFound();

    [, , $viewer] = [null, null, apiTokenFor(['competition.view-competitions'])];
    $this->postJson(competitionApiPath("competitions/{$running->getKey()}:finish"), [], apiHeaders($viewer[2]))->assertForbidden();

    expect($running->refresh()->status)->toBe(CompetitionStatus::Running)
        ->and($foreign->refresh()->status)->toBe(CompetitionStatus::Running)
        ->and(competitionApiAudited())->toBe([]);
});

it('lists the entries with their rosters, without the invite code, and records the read as personal data', function (): void {
    ['secret' => $secret, 'eventId' => $eventId] = competitionPlanningWorld();
    $competition = competitionApiDraft($eventId, CompetitionStatus::Published);
    $player = competitionEligibleUser($eventId, $competition->brand_id);
    competitionParticipantName($player, 'Real Tina', 'tina');
    $this->postJson(competitionApiPath("competitions/{$competition->getKey()}/entrants"), ['userId' => $player], apiHeaders($secret))->assertCreated();

    $response = $this->getJson(competitionApiPath("competitions/{$competition->getKey()}/entrants"), apiHeaders($secret))
        ->assertOk()
        ->assertJsonCount(1, 'data.entrants')
        ->assertJsonPath('data.entrants.0.teamName', 'tina')
        ->assertJsonPath('data.entrants.0.state', 'registered')
        ->assertJsonPath('data.entrants.0.members.0.userId', $player)
        ->assertJsonMissingPath('data.entrants.0.inviteCode');

    expect($response->getContent())->not->toContain('invite');
    expect(DB::table('audit_log_entries')->where('action', 'extensibility.api.personal-data-read')->count())->toBe(1);
});

it('refuses the entries to a token without view-competitions and to another brand\'s competition', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'eventId' => $eventId, 'operator' => $operator] = competitionPlanningWorld(['competition.manage-entrants']);
    $competition = competitionApiDraft($eventId, CompetitionStatus::Published);
    $other = competitionApiOtherBrand($operator);
    app(BrandContext::class)->set($other['brand']);
    $foreign = competitionApiDraft($other['eventId'], CompetitionStatus::Published, ['slug' => 'foreign', 'name' => 'Foreign']);
    app(BrandContext::class)->set($brand);

    $this->getJson(competitionApiPath("competitions/{$competition->getKey()}/entrants"), apiHeaders($secret))->assertForbidden();
    $this->getJson(competitionApiPath("competitions/{$foreign->getKey()}/entrants"), apiHeaders($secret))->assertForbidden();
});

it('enters a person who holds a ticket, as a team of one, tells them once and audits the token', function (): void {
    ['secret' => $secret, 'eventId' => $eventId] = competitionPlanningWorld();
    $competition = competitionApiDraft($eventId, CompetitionStatus::Published);
    $player = competitionEligibleUser($eventId, $competition->brand_id);
    competitionParticipantName($player, 'Real Tina', 'tina');
    $sent = competitionApiMessageRecorder();

    $id = $this->postJson(competitionApiPath("competitions/{$competition->getKey()}/entrants"), ['userId' => $player], apiHeaders($secret))
        ->assertCreated()
        ->assertJsonPath('data.teamName', 'tina')
        ->assertJsonPath('data.members.0.userId', $player)
        ->json('data.id');

    $mails = collect($sent->getArrayCopy());
    expect($mails)->toHaveCount(1)
        ->and($mails->first()->templateKey)->toBe('competition.entry-confirmed')
        ->and($mails->first()->recipientId)->toBe($player)
        ->and(competitionLocks())->toHaveCount(1);

    $entry = DB::table('audit_log_entries')->where('action', 'competition.entry-created')->sole();
    expect($entry->subject_id)->toBe($id)->and($entry->actor_type)->toBe('api_token');
});

it('refuses an entry the console refuses, as a 422 on entrant, and writes, sends and audits nothing', function (): void {
    ['secret' => $secret, 'eventId' => $eventId] = competitionPlanningWorld();
    $headers = apiHeaders($secret);
    $draft = competitionApiDraft($eventId, CompetitionStatus::Draft, ['slug' => 'draft', 'name' => 'Draft']);
    $published = competitionApiDraft($eventId, CompetitionStatus::Published, ['slug' => 'pub', 'name' => 'Pub']);
    $holder = competitionEligibleUser($eventId, $published->brand_id);
    competitionParticipantName($holder, 'Real Hal', 'hal');
    $stranger = (string) Str::ulid();
    $sent = competitionApiMessageRecorder();
    $before = competitionPlanningSnapshot($sent);

    // Not open to the desk: a draft.
    $this->postJson(competitionApiPath("competitions/{$draft->getKey()}/entrants"), ['userId' => $holder], $headers)->assertStatus(422)->assertJsonValidationErrors('entrant');
    // No ticket in their own name.
    $this->postJson(competitionApiPath("competitions/{$published->getKey()}/entrants"), ['userId' => $stranger, 'name' => 'Ghosts'], $headers)->assertStatus(422)->assertJsonValidationErrors('entrant');
    // Not a ULID.
    $this->postJson(competitionApiPath("competitions/{$published->getKey()}/entrants"), ['userId' => 'nobody'], $headers)->assertStatus(422)->assertJsonValidationErrors('userId');

    // A bracket already drawn.
    Stage::withoutBrandScope()->where('competition_id', $published->getKey())->update(['generated_at' => now()]);
    $this->postJson(competitionApiPath("competitions/{$published->getKey()}/entrants"), ['userId' => $holder], $headers)->assertStatus(422)->assertJsonValidationErrors('entrant');

    expect(competitionPlanningSnapshot($sent))->toEqual($before);
});

it('refuses an entry without manage-entrants and for another brand\'s competition', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'eventId' => $eventId, 'operator' => $operator] = competitionPlanningWorld(['competition.view-competitions', 'competition.manage-competitions']);
    $competition = competitionApiDraft($eventId, CompetitionStatus::Published);
    $holder = competitionEligibleUser($eventId, $competition->brand_id);
    $other = competitionApiOtherBrand($operator);
    app(BrandContext::class)->set($other['brand']);
    $foreign = competitionApiDraft($other['eventId'], CompetitionStatus::Published, ['slug' => 'foreign', 'name' => 'Foreign']);
    app(BrandContext::class)->set($brand);
    $sent = competitionApiMessageRecorder();
    $before = competitionPlanningSnapshot($sent);

    $this->postJson(competitionApiPath("competitions/{$competition->getKey()}/entrants"), ['userId' => $holder], apiHeaders($secret))->assertForbidden();
    $this->postJson(competitionApiPath("competitions/{$foreign->getKey()}/entrants"), ['userId' => $holder], apiHeaders($secret))->assertNotFound();

    expect(competitionPlanningSnapshot($sent))->toEqual($before);
});

it('enters nobody and tells nobody on a dry run of an entry, a finish or a stage edit', function (): void {
    ['secret' => $secret, 'eventId' => $eventId] = competitionPlanningWorld();
    $headers = apiHeaders($secret);
    [$competition, , $second] = competitionPlanningTwoStages($eventId);
    $running = competitionApiDraft($eventId, CompetitionStatus::Running, ['slug' => 'run', 'name' => 'Run']);
    $holder = competitionEligibleUser($eventId, $competition->brand_id);
    competitionParticipantName($holder, 'Real Hal', 'hal');
    $sent = competitionApiMessageRecorder();
    $before = competitionPlanningSnapshot($sent);
    $stages = DB::table('competition_stages')->orderBy('id')->get()->toArray();
    $dry = '?dryRun=true';

    $this->postJson(competitionApiPath("competitions/{$competition->getKey()}/entrants{$dry}"), ['userId' => $holder], $headers)
        ->assertCreated()->assertHeader('Konventix-Dry-Run', 'true')->assertJsonPath('data.members.0.userId', $holder);
    $this->postJson(competitionApiPath("competitions/{$running->getKey()}:finish{$dry}"), [], $headers)->assertOk()->assertHeader('Konventix-Dry-Run', 'true')->assertJsonPath('data.status', 'finished');
    $this->putJson(competitionApiPath("competition-stages/{$second->getKey()}{$dry}"), competitionPlanningStageBody(), $headers)->assertOk()->assertHeader('Konventix-Dry-Run', 'true');

    expect(competitionPlanningSnapshot($sent))->toEqual($before)
        ->and($running->refresh()->status)->toBe(CompetitionStatus::Running)
        ->and(DB::table('competition_stages')->orderBy('id')->get()->toArray())->toEqual($stages);
});

it('offers the finish, the stage edit and the entries list as tools but not the entry for a person', function (): void {
    $names = collect(app(McpToolRegistry::class)->all())->map(fn ($tool) => $tool->name)->all();

    expect($names)->toContain('finish_competition', 'update_competition_stage', 'list_competition_entrants')
        ->and($names)->not->toContain('add_competition_entrant');
});
