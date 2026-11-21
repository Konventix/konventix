<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Konventix\Competition\Board\Events\BoardInputChanged;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Events\CompetitionEndProjected;
use Konventix\Competition\Events\CompetitionPlanningRecorded;
use Konventix\Competition\Events\CompetitionPublished;
use Konventix\Competition\Events\CompetitionStarted;
use Konventix\Competition\Events\SignupClosed;
use Konventix\Competition\Events\SignupOpened;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\CompetitionPause;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\EventSummary;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Models\StagePlan;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Resources\Models\ResourceCompetition;
use Laravel\Pennant\Feature;

/**
 * The rest of Competition's planning through the token API (#666, second
 * part): stages, the stage plan, the board's pauses and the lifecycle moves
 * close signup, reopen signup and start, over the same Actions as the console.
 * The first part's tests are `CompetitionApiTest`. Helper names are prefixed
 * `competitionBoard`.
 */

/**
 * `competitionApiWorld()` with the schedule role the plan and the pauses need.
 *
 * @param  list<string>|null  $permissions
 * @return array{secret: string, brand: Brand, operator: Operator, eventId: string, discipline: Discipline}
 */
function competitionBoardWorld(?array $permissions = null): array
{
    return competitionApiWorld($permissions ?? ['competition.view-competitions', 'competition.manage-competitions', 'competition.manage-schedule', 'competition.manage-disciplines']);
}

/**
 * A published competition whose signup closes within a day, with two
 * incomplete teams' worth of entrants, for the mail trace. The recorder
 * stands in for Messaging.
 *
 * @return array{0: Competition, 1: ArrayObject<int, mixed>}
 */
function competitionBoardClosingSoon(string $eventId): array
{
    $sent = competitionApiMessageRecorder();
    [$competition] = competitionFieldWithRosters(2, [
        'event_id' => $eventId, 'status' => CompetitionStatus::Published, 'slug' => 'closing', 'signup_opens_at' => now()->subDay(), 'signup_closes_at' => now()->addHours(5), 'discipline_id' => Discipline::query()->value('id'),
    ]);
    Entrant::withoutBrandScope()->where('competition_id', $competition->getKey())->update(['state' => EntrantState::Incomplete->value]);

    return [$competition, $sent];
}

/**
 * Every table a lifecycle, stage or pause write can touch, the audit trail
 * and the read models other modules keep from it.
 *
 * @return array<string, mixed>
 */
function competitionBoardSnapshot(): array
{
    return collect(['competitions', 'competition_stages', 'competition_stage_plans', 'competition_pauses', 'competition_matches', 'entrants', 'audit_log_entries', 'sponsoring_competition_summaries', 'agenda_competitions', (new ResourceCompetition)->getTable()])
        ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)
            // A refused call leaves its denial in the trail; the writes this suite watches are the module's own entries.
            ->when($table === 'audit_log_entries', fn ($query) => $query->where('action', 'like', 'competition.%'))
            ->orderBy('id')->get()->toArray()])
        ->all();
}

it('lists the stages with their ids, their plans and whether each is drawn', function (): void {
    ['secret' => $secret, 'eventId' => $eventId] = competitionBoardWorld();
    $competition = competitionApiDraft($eventId);
    $headers = apiHeaders($secret);
    $first = Stage::withoutBrandScope()->where('competition_id', $competition->getKey())->sole();

    $listed = $this->getJson(competitionApiPath("competitions/{$competition->getKey()}/stages"), $headers)->assertOk()
        ->assertJsonCount(1, 'data.stages')->assertJsonPath('data.stages.0.id', $first->getKey())->assertJsonPath('data.stages.0.generated', false)
        ->assertJsonPath('data.stages.0.plan.calibrate', true)->json('data.stages.0');

    // What the read returns is what the plan write takes back.
    $this->putJson(competitionApiPath("competition-stages/{$first->getKey()}/plan"), $listed['plan'], $headers)->assertOk();
});

it('adds a stage behind the last and removes it again, entrants untouched, and audits both', function (): void {
    ['secret' => $secret, 'eventId' => $eventId] = competitionBoardWorld();
    [$competition] = competitionFieldWithRosters(4, ['event_id' => $eventId, 'status' => CompetitionStatus::Published, 'slug' => 'staged']);
    $first = Stage::factory()->create(['competition_id' => $competition->getKey(), 'sequence' => 1]);
    $headers = apiHeaders($secret);
    $path = competitionApiPath("competitions/{$competition->getKey()}/stages");

    $added = $this->postJson($path, ['name' => 'Final', 'format' => 'single_elimination', 'entrySource' => 'previous_stage', 'advanceCount' => 4], $headers)
        ->assertCreated()->assertJsonPath('data.sequence', 2)->assertJsonPath('data.entrySource', 'previous_stage')->assertJsonPath('data.generated', false)->json('data');

    // The number that advances is written onto the stage before it (D-CMP-34).
    expect($first->refresh()->advance_count)->toBe(4)
        ->and(StagePlan::withoutBrandScope()->where('stage_id', $added['id'])->count())->toBe(1);
    $this->getJson($path, $headers)->assertOk()->assertJsonCount(2, 'data.stages')->assertJsonPath('data.stages.1.name', 'Final');

    $this->deleteJson(competitionApiPath("competition-stages/{$added['id']}"), [], $headers)->assertNoContent();

    expect(Stage::withoutBrandScope()->where('competition_id', $competition->getKey())->count())->toBe(1)
        ->and(StagePlan::withoutBrandScope()->where('stage_id', $added['id'])->count())->toBe(0)
        ->and(Entrant::withoutBrandScope()->where('competition_id', $competition->getKey())->count())->toBe(4)
        ->and(competitionApiAudited())->toBe(['competition.stage-added', 'competition.stage-removed']);
});

it('refuses what the console refuses on a stage: a first stage, a middle one, a drawn one, a second stage with nothing before it, a bad body', function (): void {
    ['secret' => $secret, 'eventId' => $eventId] = competitionBoardWorld();
    [$competition] = competitionFieldWithRosters(4, ['event_id' => $eventId, 'status' => CompetitionStatus::SignupClosed, 'slug' => 'drawn']);
    $first = competitionGeneratedStage($competition);
    $headers = apiHeaders($secret);
    $stages = competitionApiPath("competitions/{$competition->getKey()}/stages");

    $second = $this->postJson($stages, ['name' => 'Two', 'format' => 'single_elimination', 'entrySource' => 'previous_stage', 'advanceCount' => 2], $headers)->assertCreated()->json('data');
    $third = $this->postJson($stages, ['name' => 'Three', 'format' => 'single_elimination', 'entrySource' => 'signup'], $headers)->assertCreated()->json('data');
    $before = Stage::withoutBrandScope()->where('competition_id', $competition->getKey())->count();

    // The first stage is the competition's own; a middle one would re-parent its successor; a drawn one holds matches.
    $this->deleteJson(competitionApiPath("competition-stages/{$first->getKey()}"), [], $headers)->assertStatus(409)->assertJsonPath('code', 'http_409');
    $this->deleteJson(competitionApiPath("competition-stages/{$second['id']}"), [], $headers)->assertStatus(409);
    Stage::withoutBrandScope()->whereKey($third['id'])->update(['generated_at' => now()]);
    $this->deleteJson(competitionApiPath("competition-stages/{$third['id']}"), [], $headers)->assertStatus(409)->assertJsonPath('detail', fn (string $detail): bool => str_contains($detail, 'undrawn last stage'));

    $this->postJson($stages, ['name' => 'Bad', 'format' => 'curling', 'entrySource' => 'signup'], $headers)->assertStatus(422)->assertJsonValidationErrors('format');
    $this->postJson($stages, ['name' => 'Bad', 'format' => 'single_elimination', 'entrySource' => 'previous_stage'], $headers)->assertStatus(422)->assertJsonValidationErrors('advanceCount');

    // The drawn bracket and its field are as they were.
    expect(Stage::withoutBrandScope()->where('competition_id', $competition->getKey())->count())->toBe($before)
        ->and($first->refresh()->isGenerated())->toBeTrue()
        ->and(CompetitionMatch::withoutBrandScope()->where('stage_id', $first->getKey())->count())->toBeGreaterThan(0)
        ->and(Entrant::withoutBrandScope()->where('competition_id', $competition->getKey())->count())->toBe(4);
});

it('replaces a stage plan whole: what is not sent is cleared, and the bracket and the field are not touched', function (): void {
    ['secret' => $secret, 'eventId' => $eventId] = competitionBoardWorld();
    [$competition] = competitionFieldWithRosters(4, ['event_id' => $eventId, 'status' => CompetitionStatus::SignupClosed, 'slug' => 'planned']);
    $stage = competitionGeneratedStage($competition);
    $headers = apiHeaders($secret);
    $path = competitionApiPath("competition-stages/{$stage->getKey()}/plan");
    $matches = DB::table('competition_matches')->orderBy('id')->get()->toArray();
    $entrants = DB::table('entrants')->orderBy('id')->get()->toArray();

    $this->putJson($path, competitionBoardPlan(), $headers)->assertOk()
        ->assertJsonPath('data.plan.turnaroundMinutes', 30)->assertJsonPath('data.plan.notes', 'Doors at 13:00')->assertJsonPath('data.plan.roundOverrides', ['winners|1' => ['turnaround' => 45]])
        ->assertJsonPath('data.generated', true);

    $this->putJson($path, ['turnaroundMinutes' => 20, 'reserveMinutes' => 5, 'calibrate' => true], $headers)->assertOk()
        ->assertJsonPath('data.plan.notes', null)->assertJsonPath('data.plan.plannedStartsAt', null)->assertJsonPath('data.plan.roundOverrides', []);

    $this->putJson($path, competitionBoardPlan(['turnaroundMinutes' => 2]), $headers)->assertStatus(422)->assertJsonValidationErrors('turnaroundMinutes');
    $this->putJson($path, [], $headers)->assertStatus(422);

    expect(DB::table('competition_matches')->orderBy('id')->get()->toArray())->toEqual($matches)
        ->and(DB::table('entrants')->orderBy('id')->get()->toArray())->toEqual($entrants)
        ->and(StagePlan::withoutBrandScope()->where('stage_id', $stage->getKey())->sole()->notes)->toBeNull()
        ->and(competitionApiAudited())->toBe(['competition.stage-plan-saved', 'competition.stage-plan-saved']);
});

it('refuses a plan once the competition is over, as the console does', function (): void {
    ['secret' => $secret, 'eventId' => $eventId] = competitionBoardWorld();
    $competition = competitionApiDraft($eventId, CompetitionStatus::Finished);
    $stage = Stage::withoutBrandScope()->where('competition_id', $competition->getKey())->sole();

    $this->putJson(competitionApiPath("competition-stages/{$stage->getKey()}/plan"), competitionBoardPlan(), apiHeaders($secret))->assertStatus(409)->assertJsonPath('code', 'http_409');

    expect(StagePlan::withoutBrandScope()->where('stage_id', $stage->getKey())->where('notes', 'Doors at 13:00')->exists())->toBeFalse()
        ->and(competitionApiAudited())->toBe([]);
});

it('tells Agenda a new projected end when a plan or a pause moves it: that is how they reach the public programme', function (): void {
    // The competition starts 2026-11-21 14:00 UTC and the pause runs 15:00 to 20:00: once that day has passed, the
    // pause lies behind "now" and moves no projected end any more (the date bomb of 2026-11-22). The clock stays
    // before the start, as on the day this was written.
    $this->travelTo(CarbonImmutable::parse('2026-11-20T10:00:00Z'));
    ['secret' => $secret, 'eventId' => $eventId, 'discipline' => $discipline] = competitionBoardWorld();
    $headers = apiHeaders($secret);
    $id = $this->postJson(competitionApiPath('competitions'), competitionApiBody($eventId, $discipline->getKey(), ['startsAt' => '2026-11-21T14:00:00+00:00']), $headers)->assertCreated()->json('data.id');
    $this->postJson(competitionApiPath("competitions/{$id}:publish"), [], $headers)->assertOk();
    $stage = Stage::withoutBrandScope()->where('competition_id', $id)->sole();
    $ends = fn (): ?string => DB::table('agenda_competitions')->where('competition_id', $id)->value('ends_at');
    $afterPlan = null;

    $this->putJson(competitionApiPath("competition-stages/{$stage->getKey()}/plan"), competitionBoardPlan(['plannedStartsAt' => '2026-11-21T14:00:00+00:00', 'turnaroundMinutes' => 600, 'roundOverrides' => []]), $headers)->assertOk();
    $afterPlan = $ends();

    $this->postJson(competitionApiPath('competition-pauses'), competitionBoardPause($eventId, ['startsAt' => '2026-11-21T15:00:00+00:00', 'endsAt' => '2026-11-21T20:00:00+00:00']), $headers)->assertCreated();

    // The block of the public programme is Agenda's row: its end follows the board.
    expect($afterPlan)->not->toBeNull()
        ->and($ends())->not->toBe($afterPlan);
});

it('lists, creates, replaces and deletes a hand-made pause, and audits each write', function (): void {
    ['secret' => $secret, 'eventId' => $eventId] = competitionBoardWorld();
    $headers = apiHeaders($secret);

    $created = $this->postJson(competitionApiPath('competition-pauses'), competitionBoardPause($eventId, ['kind' => 'slow', 'slowFactor' => 0.3]), $headers)
        ->assertCreated()->assertJsonPath('data.eventId', $eventId)->assertJsonPath('data.kind', 'slow')->assertJsonPath('data.slowFactor', 0.3)->assertJsonPath('data.fromAgenda', false)->json('data');

    $this->getJson(competitionApiPath("competition-pauses?event={$eventId}"), $headers)->assertOk()->assertJsonPath('meta.count', 1)->assertJsonPath('data.0.id', $created['id']);
    $this->getJson(competitionApiPath('competition-pauses?event=01HZZZZZZZZZZZZZZZZZZZZZZZ'), $headers)->assertOk()->assertJsonPath('meta.count', 0);

    // Read, change, send back: the extra fields of a read are ignored.
    $this->putJson(competitionApiPath("competition-pauses/{$created['id']}"), [...$created, 'label' => 'Late dinner', 'kind' => 'stop', 'slowFactor' => null], $headers)
        ->assertOk()->assertJsonPath('data.label', 'Late dinner')->assertJsonPath('data.kind', 'stop')->assertJsonPath('data.slowFactor', null);

    $this->deleteJson(competitionApiPath("competition-pauses/{$created['id']}"), [], $headers)->assertNoContent();

    expect(CompetitionPause::withoutBrandScope()->count())->toBe(0)
        ->and(competitionApiAudited())->toBe(['competition.pause-created', 'competition.pause-updated', 'competition.pause-deleted']);
});

it('pages the pauses with a cursor', function (): void {
    ['secret' => $secret, 'eventId' => $eventId] = competitionBoardWorld();
    $headers = apiHeaders($secret);
    foreach ([18, 19, 20] as $hour) {
        $this->postJson(competitionApiPath('competition-pauses'), competitionBoardPause($eventId, ['label' => "At {$hour}", 'startsAt' => "2026-11-21T{$hour}:00:00+00:00", 'endsAt' => "2026-11-21T{$hour}:30:00+00:00"]), $headers)->assertCreated();
    }

    $first = $this->getJson(competitionApiPath('competition-pauses?limit=2'), $headers)->assertOk()->assertJsonPath('meta.count', 2)->json();
    $second = $this->getJson($first['links']['next'], $headers)->assertOk()->assertJsonPath('meta.count', 1)->json();

    expect(collect([...$first['data'], ...$second['data']])->pluck('label')->all())->toBe(['At 18', 'At 19', 'At 20']);
});

it('refuses a pause the programme owns, as the console does, and leaves it as it was', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'eventId' => $eventId] = competitionBoardWorld();
    $pause = CompetitionPause::factory()->forEvent($eventId)->create(['label' => 'From the programme', 'agenda_item_id' => (string) Str::ulid()]);
    $headers = apiHeaders($secret);
    $before = DB::table('competition_pauses')->get()->toArray();

    $this->getJson(competitionApiPath('competition-pauses'), $headers)->assertOk()->assertJsonPath('data.0.fromAgenda', true);
    $this->putJson(competitionApiPath("competition-pauses/{$pause->getKey()}"), competitionBoardPause($eventId, ['label' => 'Mine']), $headers)
        ->assertStatus(409)->assertJsonPath('detail', 'This pause comes from the programme; change the programme item instead.');
    $this->deleteJson(competitionApiPath("competition-pauses/{$pause->getKey()}"), [], $headers)->assertStatus(409);

    expect(DB::table('competition_pauses')->get()->toArray())->toEqual($before)
        ->and(competitionApiAudited())->toBe([]);
});

it('refuses a pause write once the event is over, and a pause for an event that is not the brand\'s', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'eventId' => $eventId, 'operator' => $operator] = competitionBoardWorld();
    $other = competitionApiOtherBrand($operator);
    $pause = CompetitionPause::factory()->forEvent($eventId)->create();
    (new EventSummary)->forceFill(['brand_id' => $brand->getKey(), 'event_id' => $eventId, 'state' => 'concluded'])->save();
    $headers = apiHeaders($secret);

    $this->postJson(competitionApiPath('competition-pauses'), competitionBoardPause($eventId), $headers)->assertStatus(409)->assertJsonPath('detail', 'This event is over; its pauses can no longer change.');
    $this->putJson(competitionApiPath("competition-pauses/{$pause->getKey()}"), competitionBoardPause($eventId, ['label' => 'Late']), $headers)->assertStatus(409);
    $this->deleteJson(competitionApiPath("competition-pauses/{$pause->getKey()}"), [], $headers)->assertStatus(409);
    $this->postJson(competitionApiPath('competition-pauses'), competitionBoardPause($other['eventId']), $headers)->assertStatus(422)->assertJsonValidationErrors('eventId');
    $this->postJson(competitionApiPath('competition-pauses'), competitionBoardPause($eventId, ['endsAt' => '2026-11-21T17:00:00+00:00']), $headers)->assertStatus(422)->assertJsonValidationErrors('endsAt');
    $this->postJson(competitionApiPath('competition-pauses'), competitionBoardPause($eventId, ['kind' => 'slow']), $headers)->assertStatus(422)->assertJsonValidationErrors('slowFactor');

    expect(CompetitionPause::withoutBrandScope()->count())->toBe(1)->and($pause->refresh()->label)->toBe('Night');
});

it('closes signup, reopens it and starts a competition, one arrow at a time, with an audit entry for each', function (): void {
    ['secret' => $secret, 'eventId' => $eventId] = competitionBoardWorld();
    $published = competitionApiDraft($eventId, CompetitionStatus::Published);
    $headers = apiHeaders($secret);
    $id = $published->getKey();

    $this->postJson(competitionApiPath("competitions/{$id}:close-signup"), [], $headers)->assertOk()->assertJsonPath('data.status', 'signup_closed');
    $this->postJson(competitionApiPath("competitions/{$id}:reopen-signup"), [], $headers)->assertOk()->assertJsonPath('data.status', 'published');
    $this->postJson(competitionApiPath("competitions/{$id}:close-signup"), [], $headers)->assertOk();

    // A leaderboard needs no draw to start; nobody is incomplete.
    Stage::withoutBrandScope()->where('competition_id', $id)->update(['format' => 'leaderboard']);
    $this->postJson(competitionApiPath("competitions/{$id}:start"), [], $headers)->assertOk()->assertJsonPath('data.status', 'running');

    expect($published->refresh()->status)->toBe(CompetitionStatus::Running)
        ->and(competitionApiAudited())->toBe(['competition.signup-closed', 'competition.signup-reopened', 'competition.signup-closed', 'competition.started']);
});

it('answers an illegal lifecycle move with a 409 that says where the competition stands, and changes nothing', function (): void {
    ['secret' => $secret, 'eventId' => $eventId] = competitionBoardWorld();
    $draft = competitionApiDraft($eventId);
    $published = competitionApiDraft($eventId, CompetitionStatus::Published, ['name' => 'Live Cup', 'slug' => 'live']);
    $running = competitionApiDraft($eventId, CompetitionStatus::Running, ['name' => 'Run Cup', 'slug' => 'run']);
    $headers = apiHeaders($secret);

    $this->postJson(competitionApiPath("competitions/{$draft->getKey()}:close-signup"), [], $headers)->assertStatus(409)->assertJsonPath('detail', 'The competition is draft; it cannot be closed for signup.');
    $this->postJson(competitionApiPath("competitions/{$published->getKey()}:start"), [], $headers)->assertStatus(409)->assertJsonPath('detail', 'The competition is published; it cannot be started.');
    $this->postJson(competitionApiPath("competitions/{$running->getKey()}:close-signup"), [], $headers)->assertStatus(409)->assertJsonPath('detail', 'The competition is running; it cannot be closed for signup.');
    $this->postJson(competitionApiPath("competitions/{$running->getKey()}:start"), [], $headers)->assertStatus(409);

    // The table lets a draft reach `Published`, but not by reopening: that arrow is the draft's `:publish`.
    $this->postJson(competitionApiPath("competitions/{$draft->getKey()}:reopen-signup"), [], $headers)->assertStatus(409)->assertJsonPath('detail', 'The competition is draft; it cannot be reopened for signup.');
    $this->postJson(competitionApiPath("competitions/{$published->getKey()}:reopen-signup"), [], $headers)->assertStatus(409);

    expect($draft->refresh()->status)->toBe(CompetitionStatus::Draft)
        ->and($draft->published_at)->toBeNull()
        ->and($published->refresh()->status)->toBe(CompetitionStatus::Published)
        ->and($running->refresh()->status)->toBe(CompetitionStatus::Running)
        ->and(competitionApiAudited())->toBe([]);
});

it('does not let :publish take a competition whose signup is closed round the reopen check', function (): void {
    ['secret' => $secret, 'eventId' => $eventId] = competitionBoardWorld();
    [$competition] = competitionFieldWithRosters(4, ['event_id' => $eventId, 'status' => CompetitionStatus::SignupClosed, 'slug' => 'drawn']);
    competitionGeneratedStage($competition);

    $this->postJson(competitionApiPath("competitions/{$competition->getKey()}:publish"), [], apiHeaders($secret))
        ->assertStatus(409)->assertJsonPath('detail', 'The competition is signup_closed; it cannot be published.');

    expect($competition->refresh()->status)->toBe(CompetitionStatus::SignupClosed);
});

it('refuses a start the console refuses and says why: nothing drawn, an incomplete roster, a field that changed', function (): void {
    ['secret' => $secret, 'eventId' => $eventId] = competitionBoardWorld();
    $headers = apiHeaders($secret);

    // No stage has been drawn.
    $undrawn = competitionApiDraft($eventId, CompetitionStatus::SignupClosed);
    $this->postJson(competitionApiPath("competitions/{$undrawn->getKey()}:start"), [], $headers)->assertStatus(409)->assertJsonPath('detail', fn (string $detail): bool => str_contains($detail, 'no stage has been generated yet'));

    // A drawn bracket, then a roster that is incomplete.
    [$competition, $field] = competitionFieldWithRosters(4, ['event_id' => $eventId, 'status' => CompetitionStatus::SignupClosed, 'slug' => 'drawn']);
    competitionGeneratedStage($competition);
    $field[0]->forceFill(['state' => EntrantState::Incomplete])->save();
    $this->postJson(competitionApiPath("competitions/{$competition->getKey()}:start"), [], $headers)->assertStatus(409)->assertJsonPath('detail', fn (string $detail): bool => str_contains($detail, 'still incomplete'));

    // Complete again but one more entrant than the draw holds.
    $field[0]->forceFill(['state' => EntrantState::Registered])->save();
    Entrant::factory()->create(['competition_id' => $competition->getKey(), 'seed' => 5]);
    $this->postJson(competitionApiPath("competitions/{$competition->getKey()}:start"), [], $headers)->assertStatus(409)->assertJsonPath('detail', fn (string $detail): bool => str_contains($detail, 'the field changed after the bracket was drawn'));

    expect($undrawn->refresh()->status)->toBe(CompetitionStatus::SignupClosed)
        ->and($competition->refresh()->status)->toBe(CompetitionStatus::SignupClosed);

    // Without the surprise entrant the same competition starts.
    Entrant::withoutBrandScope()->where('seed', 5)->delete();
    $this->postJson(competitionApiPath("competitions/{$competition->getKey()}:start"), [], $headers)->assertOk()->assertJsonPath('data.status', 'running');
});

it('refuses to reopen signup over a drawn bracket and says so', function (): void {
    ['secret' => $secret, 'eventId' => $eventId] = competitionBoardWorld();
    [$competition] = competitionFieldWithRosters(4, ['event_id' => $eventId, 'status' => CompetitionStatus::SignupClosed, 'slug' => 'drawn']);
    competitionGeneratedStage($competition);

    $this->postJson(competitionApiPath("competitions/{$competition->getKey()}:reopen-signup"), [], apiHeaders($secret))
        ->assertStatus(409)->assertJsonPath('detail', fn (string $detail): bool => str_contains($detail, 'its bracket is drawn'));

    expect($competition->refresh()->status)->toBe(CompetitionStatus::SignupClosed);
});

it('mails nobody when signup is closed or a competition is started, and withdraws nobody', function (): void {
    ['secret' => $secret, 'eventId' => $eventId] = competitionBoardWorld();
    $headers = apiHeaders($secret);
    [$closing, $sent] = competitionBoardClosingSoon($eventId);
    Mail::fake();

    $this->postJson(competitionApiPath("competitions/{$closing->getKey()}:close-signup"), [], $headers)->assertOk()->assertJsonPath('data.entrantCount', 2);

    // Incomplete rosters wait for the organizer; closing neither withdraws nor tells them.
    expect(Entrant::withoutBrandScope()->where('competition_id', $closing->getKey())->where('state', EntrantState::Incomplete->value)->count())->toBe(2)
        ->and($sent)->toHaveCount(0);

    // The tick has nothing to remind on a closed competition either.
    $this->artisan('competition:signup-tick')->assertSuccessful();
    expect($sent)->toHaveCount(0);

    [$ready] = competitionFieldWithRosters(4, ['event_id' => $eventId, 'status' => CompetitionStatus::SignupClosed, 'slug' => 'ready']);
    competitionGeneratedStage($ready);
    $this->postJson(competitionApiPath("competitions/{$ready->getKey()}:start"), [], $headers)->assertOk();

    expect($sent)->toHaveCount(0);
    Mail::assertNothingSent();
});

it('can arm the one signup-closing reminder by reopening: the tick, not the call, mails the incomplete teams, and a dry run arms nothing', function (): void {
    ['secret' => $secret, 'eventId' => $eventId] = competitionBoardWorld();
    $headers = apiHeaders($secret);
    [$competition, $sent] = competitionBoardClosingSoon($eventId);
    $competition->forceFill(['status' => CompetitionStatus::SignupClosed])->save();

    // A dry run reopens nothing, so the tick finds nothing to remind.
    $this->postJson(competitionApiPath("competitions/{$competition->getKey()}:reopen-signup?dryRun=true"), [], $headers)->assertOk()->assertHeader('Konventix-Dry-Run', 'true');
    $this->artisan('competition:signup-tick')->assertSuccessful();
    expect($sent)->toHaveCount(0)->and($competition->refresh()->status)->toBe(CompetitionStatus::SignupClosed);

    $this->postJson(competitionApiPath("competitions/{$competition->getKey()}:reopen-signup"), [], $headers)->assertOk()->assertJsonPath('data.status', 'published');
    expect($sent)->toHaveCount(0);

    $this->artisan('competition:signup-tick')->assertSuccessful();

    // One reminder per captain of an incomplete team, once per competition.
    expect($sent)->toHaveCount(2)
        ->and(collect($sent)->map(fn ($request) => $request->templateKey)->unique()->values()->all())->toBe(['competition.signup-closing-team']);
    $this->artisan('competition:signup-tick')->assertSuccessful();
    expect($sent)->toHaveCount(2);
});

it('runs every dry-run-safe stage, plan, pause and lifecycle write dry: tables, audit trail, read models and listeners stay as they were', function (): void {
    ['secret' => $secret, 'eventId' => $eventId, 'discipline' => $discipline] = competitionBoardWorld();
    $headers = apiHeaders($secret);
    $published = competitionApiDraft($eventId, CompetitionStatus::Published, ['name' => 'Live Cup', 'slug' => 'live', 'starts_at' => '2026-11-21 14:00:00']);
    $stage = Stage::withoutBrandScope()->where('competition_id', $published->getKey())->sole();
    // The programme's block and the other modules' summaries exist, so a leaking listener would change them.
    event(new CompetitionPublished($published->getKey(), $eventId, $discipline->getKey(), $published->brand_id, 'Live Cup', 'live', 'published', '2026-11-21T14:00:00+00:00', now()->toIso8601String()));
    $hand = CompetitionPause::factory()->forEvent($eventId)->create();
    [$closed] = competitionFieldWithRosters(4, ['event_id' => $eventId, 'status' => CompetitionStatus::SignupClosed, 'slug' => 'closed']);
    $drawn = competitionGeneratedStage($closed);
    [$undrawn] = competitionFieldWithRosters(2, ['event_id' => $eventId, 'status' => CompetitionStatus::SignupClosed, 'slug' => 'undrawn']);
    Stage::factory()->create(['competition_id' => $undrawn->getKey(), 'sequence' => 1]);
    $sent = competitionApiMessageRecorder();
    $before = competitionBoardSnapshot();
    $heard = new ArrayObject;
    foreach ([BoardInputChanged::class, CompetitionEndProjected::class, CompetitionStarted::class, SignupClosed::class, SignupOpened::class, CompetitionPlanningRecorded::class] as $class) {
        Event::listen($class, function () use ($heard, $class): void {
            $heard->append(class_basename($class));
        });
    }
    $dry = '?dryRun=true';
    $second = ['name' => 'Final', 'format' => 'single_elimination', 'entrySource' => 'previous_stage', 'advanceCount' => 2];

    $this->postJson(competitionApiPath("competitions/{$published->getKey()}/stages{$dry}"), $second, $headers)->assertCreated()->assertHeader('Konventix-Dry-Run', 'true');
    $this->putJson(competitionApiPath("competition-stages/{$stage->getKey()}/plan{$dry}"), competitionBoardPlan(['turnaroundMinutes' => 600]), $headers)->assertOk()->assertJsonPath('data.plan.turnaroundMinutes', 600);
    $this->postJson(competitionApiPath("competition-pauses{$dry}"), competitionBoardPause($eventId), $headers)->assertCreated();
    $this->putJson(competitionApiPath("competition-pauses/{$hand->getKey()}{$dry}"), competitionBoardPause($eventId, ['label' => 'Changed']), $headers)->assertOk()->assertJsonPath('data.label', 'Changed');
    $this->deleteJson(competitionApiPath("competition-pauses/{$hand->getKey()}{$dry}"), [], $headers)->assertNoContent();
    $this->postJson(competitionApiPath("competitions/{$published->getKey()}:close-signup{$dry}"), [], $headers)->assertOk()->assertJsonPath('data.status', 'signup_closed');
    $this->postJson(competitionApiPath("competitions/{$undrawn->getKey()}:reopen-signup{$dry}"), [], $headers)->assertOk()->assertJsonPath('data.status', 'published');
    $this->postJson(competitionApiPath("competitions/{$closed->getKey()}:start{$dry}"), [], $headers)->assertOk()->assertJsonPath('data.status', 'running');
    expect(competitionBoardSnapshot())->toEqual($before)
        ->and($heard->getArrayCopy())->toBe([])
        ->and($sent)->toHaveCount(0);

    // A stage that can go, removed dry: it stays, with its plan row.
    $extra = $this->postJson(competitionApiPath("competitions/{$undrawn->getKey()}/stages"), $second, $headers)->assertCreated()->json('data.id');
    $heard->exchangeArray([]);
    $beforeDelete = competitionBoardSnapshot();
    $this->deleteJson(competitionApiPath("competition-stages/{$extra}{$dry}"), [], $headers)->assertNoContent();

    expect(competitionBoardSnapshot())->toEqual($beforeDelete)
        ->and(Stage::withoutBrandScope()->whereKey($extra)->exists())->toBeTrue()
        ->and(StagePlan::withoutBrandScope()->where('stage_id', $extra)->exists())->toBeTrue()
        ->and($heard->getArrayCopy())->toBe([])
        ->and($drawn->refresh()->isGenerated())->toBeTrue();
});

it('hears every one of those writes when they are real, so the empty list of a dry run is not blindness', function (): void {
    ['secret' => $secret, 'eventId' => $eventId] = competitionBoardWorld();
    $headers = apiHeaders($secret);
    $published = competitionApiDraft($eventId, CompetitionStatus::Published, ['starts_at' => '2026-11-21 14:00:00']);
    [$closed] = competitionFieldWithRosters(4, ['event_id' => $eventId, 'status' => CompetitionStatus::SignupClosed, 'slug' => 'closed']);
    competitionGeneratedStage($closed);
    $heard = new ArrayObject;
    foreach ([BoardInputChanged::class, CompetitionStarted::class, SignupClosed::class, SignupOpened::class] as $class) {
        Event::listen($class, function () use ($heard, $class): void {
            $heard->append(class_basename($class));
        });
    }

    $this->postJson(competitionApiPath("competitions/{$published->getKey()}:close-signup"), [], $headers)->assertOk();
    $this->postJson(competitionApiPath("competitions/{$published->getKey()}:reopen-signup"), [], $headers)->assertOk();
    $this->postJson(competitionApiPath("competitions/{$closed->getKey()}:start"), [], $headers)->assertOk();
    $this->postJson(competitionApiPath('competition-pauses'), competitionBoardPause($eventId), $headers)->assertCreated();

    expect($heard->getArrayCopy())->toContain('SignupClosed', 'SignupOpened', 'CompetitionStarted', 'BoardInputChanged');
});

it('refuses every write without its capability, and writes nothing: the schedule role is not the organizer role', function (): void {
    ['secret' => $secret, 'eventId' => $eventId] = competitionBoardWorld(['competition.view-competitions', 'competition.manage-schedule']);
    $competition = competitionApiDraft($eventId, CompetitionStatus::Published);
    $stage = Stage::withoutBrandScope()->where('competition_id', $competition->getKey())->sole();
    $pause = CompetitionPause::factory()->forEvent($eventId)->create();
    $headers = apiHeaders($secret);
    $id = $competition->getKey();
    $before = competitionBoardSnapshot();

    // `manage-schedule` writes the plan and the pauses; stages and the lifecycle are `manage-competitions`.
    $this->postJson(competitionApiPath("competitions/{$id}/stages"), ['name' => 'Final', 'format' => 'single_elimination', 'entrySource' => 'signup'], $headers)->assertForbidden();
    $this->deleteJson(competitionApiPath("competition-stages/{$stage->getKey()}"), [], $headers)->assertForbidden();
    foreach (['close-signup', 'reopen-signup', 'start'] as $arrow) {
        $this->postJson(competitionApiPath("competitions/{$id}:{$arrow}"), [], $headers)->assertForbidden();
    }
    expect(competitionBoardSnapshot())->toEqual($before);

    $this->getJson(competitionApiPath("competitions/{$id}/stages"), $headers)->assertOk();
    $this->getJson(competitionApiPath('competition-pauses'), $headers)->assertOk();
    $this->putJson(competitionApiPath("competition-stages/{$stage->getKey()}/plan"), competitionBoardPlan(), $headers)->assertOk();
    $this->putJson(competitionApiPath("competition-pauses/{$pause->getKey()}"), competitionBoardPause($eventId), $headers)->assertOk();
});

it('refuses the plan and the pauses to the organizer role without manage-schedule, and everything to a viewer', function (): void {
    ['secret' => $secret, 'eventId' => $eventId] = competitionBoardWorld(['competition.view-competitions', 'competition.manage-competitions']);
    $competition = competitionApiDraft($eventId, CompetitionStatus::Published);
    $stage = Stage::withoutBrandScope()->where('competition_id', $competition->getKey())->sole();
    $pause = CompetitionPause::factory()->forEvent($eventId)->create();
    $headers = apiHeaders($secret);
    $before = competitionBoardSnapshot();

    $this->putJson(competitionApiPath("competition-stages/{$stage->getKey()}/plan"), competitionBoardPlan(), $headers)->assertForbidden();
    $this->postJson(competitionApiPath('competition-pauses'), competitionBoardPause($eventId), $headers)->assertForbidden();
    $this->putJson(competitionApiPath("competition-pauses/{$pause->getKey()}"), competitionBoardPause($eventId), $headers)->assertForbidden();
    $this->deleteJson(competitionApiPath("competition-pauses/{$pause->getKey()}"), [], $headers)->assertForbidden();

    expect(competitionBoardSnapshot())->toEqual($before);
});

it('refuses a viewer every write', function (): void {
    ['secret' => $secret, 'eventId' => $eventId] = competitionBoardWorld(['competition.view-competitions']);
    $competition = competitionApiDraft($eventId, CompetitionStatus::Published);
    $stage = Stage::withoutBrandScope()->where('competition_id', $competition->getKey())->sole();
    $headers = apiHeaders($secret);
    $before = competitionBoardSnapshot();

    $this->postJson(competitionApiPath("competitions/{$competition->getKey()}:close-signup"), [], $headers)->assertForbidden();
    $this->putJson(competitionApiPath("competition-stages/{$stage->getKey()}/plan"), competitionBoardPlan(), $headers)->assertForbidden();
    $this->postJson(competitionApiPath('competition-pauses'), competitionBoardPause($eventId), $headers)->assertForbidden();
    $this->getJson(competitionApiPath("competitions/{$competition->getKey()}/stages"), $headers)->assertOk();

    expect(competitionBoardSnapshot())->toEqual($before);
});

it('answers 403 on every new endpoint of a brand that has Competition off, and writes nothing', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'eventId' => $eventId] = competitionBoardWorld();
    $competition = competitionApiDraft($eventId, CompetitionStatus::Published);
    $stage = Stage::withoutBrandScope()->where('competition_id', $competition->getKey())->sole();
    $pause = CompetitionPause::factory()->forEvent($eventId)->create();
    $id = $competition->getKey();
    Feature::for($brand)->deactivate(app(ModuleGate::class)->featureName('competition'));
    $headers = apiHeaders($secret);
    $before = competitionBoardSnapshot();

    $this->getJson(competitionApiPath("competitions/{$id}/stages"), $headers)->assertForbidden();
    $this->postJson(competitionApiPath("competitions/{$id}/stages"), ['name' => 'Final', 'format' => 'single_elimination', 'entrySource' => 'signup'], $headers)->assertForbidden();
    $this->deleteJson(competitionApiPath("competition-stages/{$stage->getKey()}"), [], $headers)->assertForbidden();
    $this->putJson(competitionApiPath("competition-stages/{$stage->getKey()}/plan"), competitionBoardPlan(), $headers)->assertForbidden();
    $this->getJson(competitionApiPath('competition-pauses'), $headers)->assertForbidden();
    $this->postJson(competitionApiPath('competition-pauses'), competitionBoardPause($eventId), $headers)->assertForbidden();
    $this->putJson(competitionApiPath("competition-pauses/{$pause->getKey()}"), competitionBoardPause($eventId), $headers)->assertForbidden();
    $this->deleteJson(competitionApiPath("competition-pauses/{$pause->getKey()}"), [], $headers)->assertForbidden();
    foreach (['close-signup', 'reopen-signup', 'start'] as $arrow) {
        $this->postJson(competitionApiPath("competitions/{$id}:{$arrow}"), [], $headers)->assertForbidden();
    }

    expect(competitionBoardSnapshot())->toEqual($before);
});

it('cannot reach another brand\'s stage, pause or competition, by path or in a list', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'eventId' => $eventId, 'operator' => $operator] = competitionBoardWorld();
    $other = competitionApiOtherBrand($operator);
    app(BrandContext::class)->set($other['brand']);
    $foreign = competitionApiDraft($other['eventId'], CompetitionStatus::Published, ['name' => 'Foreign Cup', 'slug' => 'foreign']);
    $foreignStage = Stage::withoutBrandScope()->where('competition_id', $foreign->getKey())->sole();
    $foreignPause = CompetitionPause::factory()->forEvent($other['eventId'])->create();
    app(BrandContext::class)->set($brand);
    CompetitionPause::factory()->forEvent($eventId)->create(['label' => 'Mine']);
    $headers = apiHeaders($secret);
    $before = competitionBoardSnapshot();

    $this->getJson(competitionApiPath("competitions/{$foreign->getKey()}/stages"), $headers)->assertNotFound();
    $this->postJson(competitionApiPath("competitions/{$foreign->getKey()}/stages"), ['name' => 'Final', 'format' => 'single_elimination', 'entrySource' => 'signup'], $headers)->assertNotFound();
    $this->deleteJson(competitionApiPath("competition-stages/{$foreignStage->getKey()}"), [], $headers)->assertNotFound();
    $this->putJson(competitionApiPath("competition-stages/{$foreignStage->getKey()}/plan"), competitionBoardPlan(), $headers)->assertNotFound();
    $this->putJson(competitionApiPath("competition-pauses/{$foreignPause->getKey()}"), competitionBoardPause($eventId), $headers)->assertNotFound();
    $this->deleteJson(competitionApiPath("competition-pauses/{$foreignPause->getKey()}"), [], $headers)->assertNotFound();
    foreach (['close-signup', 'reopen-signup', 'start'] as $arrow) {
        $this->postJson(competitionApiPath("competitions/{$foreign->getKey()}:{$arrow}"), [], $headers)->assertNotFound();
    }
    $this->deleteJson(competitionApiPath('competition-stages/not-a-ulid'), [], $headers)->assertNotFound();

    expect(collect($this->getJson(competitionApiPath('competition-pauses'), $headers)->assertOk()->json('data'))->pluck('label')->all())->toBe(['Mine'])
        ->and(competitionBoardSnapshot())->toEqual($before);
});

it('leaves one audit entry per write naming the token, and none for a read or a refusal', function (): void {
    ['secret' => $secret, 'eventId' => $eventId] = competitionBoardWorld();
    $headers = apiHeaders($secret);
    $competition = competitionApiDraft($eventId, CompetitionStatus::Published);
    $stage = Stage::withoutBrandScope()->where('competition_id', $competition->getKey())->sole();

    $this->getJson(competitionApiPath("competitions/{$competition->getKey()}/stages"), $headers)->assertOk();
    $this->postJson(competitionApiPath("competitions/{$competition->getKey()}:start"), [], $headers)->assertStatus(409);
    $this->putJson(competitionApiPath("competition-stages/{$stage->getKey()}/plan"), competitionBoardPlan(), $headers)->assertOk();
    $this->postJson(competitionApiPath("competitions/{$competition->getKey()}:close-signup"), [], $headers)->assertOk();

    $entries = DB::table('audit_log_entries')->where('action', 'like', 'competition.%')->orderBy('occurred_at')->orderBy('id')->get();
    expect($entries->pluck('action')->all())->toBe(['competition.stage-plan-saved', 'competition.signup-closed'])
        ->and($entries->pluck('actor_type')->unique()->all())->toBe(['api_token'])
        ->and($entries->pluck('subject_id')->all())->toBe([$stage->getKey(), $competition->getKey()]);
});
