<?php

declare(strict_types=1);

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Konventix\Admission\Events\AdmissionLockReleased;
use Konventix\Competition\Board\Events\BoardInputChanged;
use Konventix\Competition\Data\CompetitionData;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Events\CompetitionCancelled;
use Konventix\Competition\Events\CompetitionCreated;
use Konventix\Competition\Events\CompetitionDetailsChanged;
use Konventix\Competition\Events\CompetitionPlanningRecorded;
use Konventix\Competition\Events\CompetitionPublished;
use Konventix\Competition\Events\CompetitionRescheduled;
use Konventix\Competition\Events\CompetitionUnpublished;
use Konventix\Competition\Events\MatchCancelled;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionPrize;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\Stage;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;

/**
 * Competition's planning through the token API (#666): the console's
 * discipline, competition and prize writes over the same finder Queries,
 * `CompetitionData` and Actions, so the answers are the console's (ADR-0073,
 * ADR-0015). Helper names are prefixed `competitionApi`.
 */

/** @return array<string, mixed> */
function competitionApiDisciplineBody(array $overrides = []): array
{
    return [
        'kind' => 'video_game', 'name' => 'Pinball', 'slug' => 'pinball', 'teamSize' => 2, 'avgMatchMinutes' => 20, 'allowDraws' => false,
        ...$overrides,
    ];
}

/**
 * Listens to every event a planning write can raise, so a test can say what
 * was heard. Real listeners still run: this only watches.
 *
 * @return ArrayObject<int, string>
 */
function competitionApiHeard(): ArrayObject
{
    $heard = new ArrayObject;

    foreach ([
        CompetitionCreated::class, CompetitionDetailsChanged::class, CompetitionRescheduled::class, CompetitionPublished::class,
        CompetitionUnpublished::class, CompetitionCancelled::class, CompetitionPlanningRecorded::class, BoardInputChanged::class,
        MatchCancelled::class, AdmissionLockReleased::class,
    ] as $class) {
        Event::listen($class, function () use ($heard, $class): void {
            $heard->append(class_basename($class));
        });
    }

    return $heard;
}

it('creates, lists, reads and updates a discipline, and audits the token that did it', function (): void {
    ['secret' => $secret] = competitionApiWorld();
    $headers = apiHeaders($secret);

    $created = $this->postJson(competitionApiPath('disciplines'), competitionApiDisciplineBody(), $headers)
        ->assertCreated()
        ->assertJsonPath('data.name', 'Pinball')
        ->assertJsonPath('data.kind', 'video_game')
        ->assertJsonPath('data.teamSize', 2)
        ->json('data');

    // The discipline the world already holds and the new one.
    $this->getJson(competitionApiPath('disciplines'), $headers)->assertOk()->assertJsonPath('meta.count', 2);
    $this->getJson(competitionApiPath('disciplines?search=pin'), $headers)->assertOk()->assertJsonPath('meta.count', 1)->assertJsonPath('data.0.id', $created['id']);

    // Read, change, write back: what a read returns is what an update takes.
    $this->putJson(competitionApiPath("disciplines/{$created['id']}"), [...Arr::except($created, ['id']), 'name' => 'Pinball Pro'], $headers)
        ->assertOk()->assertJsonPath('data.name', 'Pinball Pro');

    expect(Discipline::withoutBrandScope()->whereKey($created['id'])->value('name'))->toBe('Pinball Pro');

    $entries = DB::table('audit_log_entries')->whereIn('action', ['competition.discipline-created', 'competition.discipline-updated'])->orderBy('occurred_at')->get();
    expect($entries->pluck('action')->all())->toBe(['competition.discipline-created', 'competition.discipline-updated'])
        ->and($entries->pluck('actor_type')->unique()->all())->toBe(['api_token'])
        ->and($entries->pluck('subject_id')->unique()->all())->toBe([$created['id']]);
});

it('pages the disciplines and the competitions with a cursor', function (): void {
    ['secret' => $secret, 'eventId' => $eventId] = competitionApiWorld();
    Discipline::factory()->count(2)->create();
    foreach (['one', 'two', 'three'] as $slug) {
        competitionApiDraft($eventId, attributes: ['name' => $slug, 'slug' => $slug]);
    }
    $headers = apiHeaders($secret);

    $first = $this->getJson(competitionApiPath('competitions?limit=2'), $headers)->assertOk()->assertJsonPath('meta.count', 2)->json();
    expect($first['links']['next'])->not->toBeNull();

    $second = $this->getJson($first['links']['next'], $headers)->assertOk()->assertJsonPath('meta.count', 1)->json();
    expect($second['links']['next'])->toBeNull()
        ->and(collect([...$first['data'], ...$second['data']])->pluck('slug')->sort()->values()->all())->toBe(['one', 'three', 'two']);

    $this->getJson(competitionApiPath('disciplines?limit=2'), $headers)->assertOk()->assertJsonPath('meta.count', 2)->assertJsonPath('links.next', fn ($next) => $next !== null);
});

it('filters the competition list by event, status and name', function (): void {
    ['secret' => $secret, 'eventId' => $eventId] = competitionApiWorld();
    $otherEvent = competitionConsoleEvent(Brand::query()->where('slug', 'sxlan')->sole(), 'Second Fest');
    competitionApiDraft($eventId, attributes: ['name' => 'Alpha Cup', 'slug' => 'alpha']);
    competitionApiDraft($otherEvent, CompetitionStatus::Published, ['name' => 'Beta Cup', 'slug' => 'beta']);
    $headers = apiHeaders($secret);

    $this->getJson(competitionApiPath("competitions?event={$otherEvent}"), $headers)->assertOk()->assertJsonPath('meta.count', 1)->assertJsonPath('data.0.slug', 'beta');
    $this->getJson(competitionApiPath('competitions?status=draft'), $headers)->assertOk()->assertJsonPath('meta.count', 1)->assertJsonPath('data.0.slug', 'alpha');
    $this->getJson(competitionApiPath('competitions?search=beta'), $headers)->assertOk()->assertJsonPath('meta.count', 1);
    $this->getJson(competitionApiPath('competitions?status=bogus'), $headers)->assertStatus(422)->assertJsonValidationErrors('status');
});

it('creates a draft competition with its first stage and reads back what an update takes', function (): void {
    ['secret' => $secret, 'eventId' => $eventId, 'discipline' => $discipline] = competitionApiWorld();
    $headers = apiHeaders($secret);

    $created = $this->postJson(competitionApiPath('competitions'), competitionApiBody($eventId, $discipline->getKey(), ['startsAt' => '2026-11-21T14:00:00+01:00']), $headers)
        ->assertCreated()
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.publishedAt', null)
        ->assertJsonPath('data.entrantCount', 0)
        ->assertJsonPath('data.stageGenerated', false)
        ->assertJsonPath('data.stageFormat', 'single_elimination')
        ->assertJsonPath('data.startsAt', '2026-11-21T13:00:00+00:00')
        ->json('data');

    $competition = Competition::withoutBrandScope()->sole();
    expect($competition->status)->toBe(CompetitionStatus::Draft)
        ->and($competition->event_id)->toBe($eventId)
        ->and(Stage::withoutBrandScope()->where('competition_id', $competition->getKey())->count())->toBe(1);

    // The read carries every field of the form, so a client can send it back whole.
    $shown = $this->getJson(competitionApiPath("competitions/{$created['id']}"), $headers)->assertOk()->json('data');
    $formFields = array_keys(CompetitionData::ofCompetition($competition, null)->toArray());
    expect(array_diff($formFields, array_keys($shown)))->toBe([]);

    $this->putJson(competitionApiPath("competitions/{$created['id']}"), [...Arr::except($shown, ['id', 'status', 'publishedAt', 'entrantCount', 'stageGenerated']), 'name' => 'Main Cup 2', 'maxEntrants' => 32], $headers)
        ->assertOk()->assertJsonPath('data.name', 'Main Cup 2')->assertJsonPath('data.maxEntrants', 32);

    expect($competition->refresh()->name)->toBe('Main Cup 2')
        ->and(competitionApiAudited())->toBe(['competition.created', 'competition.updated']);
});

it('reads and writes a competition\'s board priority through the API (#790)', function (): void {
    ['secret' => $secret, 'eventId' => $eventId, 'discipline' => $discipline] = competitionApiWorld();
    $headers = apiHeaders($secret);

    $created = $this->postJson(competitionApiPath('competitions'), competitionApiBody($eventId, $discipline->getKey(), ['priority' => 'high']), $headers)
        ->assertCreated()->assertJsonPath('data.priority', 'high')->json('data');

    $this->putJson(competitionApiPath("competitions/{$created['id']}"), [...Arr::except($created, ['id', 'status', 'publishedAt', 'entrantCount', 'stageGenerated']), 'priority' => 'low'], $headers)
        ->assertOk()->assertJsonPath('data.priority', 'low');
    $this->getJson(competitionApiPath("competitions/{$created['id']}"), $headers)->assertOk()->assertJsonPath('data.priority', 'low');

    $this->putJson(competitionApiPath("competitions/{$created['id']}"), [...Arr::except($created, ['id', 'status', 'publishedAt', 'entrantCount', 'stageGenerated']), 'priority' => 'urgent'], $headers)
        ->assertUnprocessable();
});

it('refuses what the console refuses: cross-field stage rules, the deadline, the slug, a foreign discipline or event', function (): void {
    ['secret' => $secret, 'eventId' => $eventId, 'discipline' => $discipline, 'operator' => $operator] = competitionApiWorld();
    $other = competitionApiOtherBrand($operator);
    $headers = apiHeaders($secret);
    $post = fn (array $overrides) => $this->postJson(competitionApiPath('competitions'), competitionApiBody($eventId, $discipline->getKey(), $overrides), $headers);

    // Grand Prix: the lobby rules read each other (lobbies by standings need a reshuffled stage).
    $post(['stageFormat' => 'grand_prix', 'stageSettings' => ['lobby_mode' => 'fixed', 'lobby_draw' => 'standings']])
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('stageSettings.lobby_draw');
    $post(['stageFormat' => 'grand_prix', 'stageSettings' => ['lobby_size' => 99]])
        ->assertStatus(422)->assertJsonValidationErrors('stageSettings.lobby_size');
    $post(['stageFormat' => 'curling'])->assertStatus(422)->assertJsonValidationErrors('stageFormat');
    $post(['startsAt' => '2026-11-21T14:00:00+00:00', 'mustFinishBy' => '2026-11-21T13:00:00+00:00'])->assertStatus(422)->assertJsonValidationErrors('mustFinishBy');
    $post(['name' => ''])->assertStatus(422)->assertJsonValidationErrors('name');
    $post(['eventId' => $other['eventId']])->assertStatus(422)->assertJsonValidationErrors('eventId');
    $post(['eventId' => '01HZZZZZZZZZZZZZZZZZZZZZZZ'])->assertStatus(422)->assertJsonValidationErrors('eventId');
    $post(['disciplineId' => $other['discipline']->getKey()])->assertStatus(422)->assertJsonValidationErrors('disciplineId');
    $post([])->assertCreated();
    $post([])->assertStatus(422)->assertJsonValidationErrors('slug');

    expect(Competition::withoutBrandScope()->count())->toBe(1);
});

it('refuses an update that moves an entered competition to another event, as the console does', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'eventId' => $eventId, 'discipline' => $discipline] = competitionApiWorld();
    $second = competitionConsoleEvent($brand, 'Second Fest');
    $competition = competitionApiDraft($eventId, CompetitionStatus::Published, ['discipline_id' => $discipline->getKey()]);
    Entrant::factory()->create(['competition_id' => $competition->getKey(), 'state' => EntrantState::Registered]);

    $this->putJson(competitionApiPath("competitions/{$competition->getKey()}"), competitionApiBody($second, $discipline->getKey()), apiHeaders($secret))
        ->assertStatus(422)->assertJsonValidationErrors('eventId');

    expect($competition->refresh()->event_id)->toBe($eventId);
});

it('reads no entrant: a competition carries a count', function (): void {
    ['secret' => $secret, 'eventId' => $eventId] = competitionApiWorld();
    $competition = competitionApiDraft($eventId, CompetitionStatus::Published);
    Entrant::factory()->count(2)->create(['competition_id' => $competition->getKey(), 'state' => EntrantState::Registered]);
    Entrant::factory()->create(['competition_id' => $competition->getKey(), 'state' => EntrantState::Incomplete]);
    Entrant::factory()->create(['competition_id' => $competition->getKey(), 'state' => EntrantState::Withdrawn]);

    $body = $this->getJson(competitionApiPath("competitions/{$competition->getKey()}"), apiHeaders($secret))->assertOk()->assertJsonPath('data.entrantCount', 3)->json('data');

    expect(array_keys($body))->not->toContain('entrants', 'members', 'captain', 'email')
        ->and(json_encode($body))->not->toContain('@');
});

it('publishes, unpublishes and cancels one arrow at a time, and refuses an illegal move with a 409 that says where it stands', function (): void {
    ['secret' => $secret, 'eventId' => $eventId] = competitionApiWorld();
    $competition = competitionApiDraft($eventId);
    $id = $competition->getKey();
    $headers = apiHeaders($secret);

    // A draft cannot be unpublished or reopened; nothing has changed.
    $this->postJson(competitionApiPath("competitions/{$id}:unpublish"), [], $headers)
        ->assertStatus(409)->assertJsonPath('code', 'http_409')->assertJsonPath('detail', 'The competition is draft; it cannot be unpublished.');

    $this->postJson(competitionApiPath("competitions/{$id}:publish"), [], $headers)
        ->assertOk()->assertJsonPath('data.status', 'published')->assertJsonPath('data.publishedAt', fn ($at) => $at !== null);
    expect($competition->refresh()->status)->toBe(CompetitionStatus::Published);

    $this->postJson(competitionApiPath("competitions/{$id}:publish"), [], $headers)
        ->assertStatus(409)->assertJsonPath('detail', 'The competition is published; it cannot be published.');

    $this->postJson(competitionApiPath("competitions/{$id}:unpublish"), [], $headers)->assertOk()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.publishedAt', null);
    $this->postJson(competitionApiPath("competitions/{$id}:publish"), [], $headers)->assertOk();
    $this->postJson(competitionApiPath("competitions/{$id}:cancel"), [], $headers)->assertOk()->assertJsonPath('data.status', 'cancelled');

    // Cancelled is final.
    foreach (['publish', 'unpublish', 'cancel'] as $arrow) {
        $this->postJson(competitionApiPath("competitions/{$id}:{$arrow}"), [], $headers)->assertStatus(409)->assertJsonPath('code', 'http_409');
    }

    // A finished competition is history: not even a cancel.
    $finished = competitionApiDraft($eventId, CompetitionStatus::Finished, ['slug' => 'done', 'name' => 'Done Cup']);
    $this->postJson(competitionApiPath("competitions/{$finished->getKey()}:cancel"), [], $headers)->assertStatus(409);
    expect($finished->refresh()->status)->toBe(CompetitionStatus::Finished)
        ->and(competitionApiAudited())->toBe(['competition.published', 'competition.unpublished', 'competition.published', 'competition.cancelled']);

    // Finishing has its own endpoint since #687 (`CompetitionPlanningApiTest`); an arrow nobody built is a 404.
    $this->postJson(competitionApiPath("competitions/{$id}:resurrect"), [], $headers)->assertNotFound();
});

it('cancels a running competition: entrants stay, the competition is marked, nobody is mailed', function (): void {
    ['secret' => $secret, 'eventId' => $eventId] = competitionApiWorld();
    $sent = competitionApiMessageRecorder();
    Mail::fake();
    [$competition] = competitionFieldWithRosters(4, ['event_id' => $eventId, 'status' => CompetitionStatus::Running, 'slug' => 'running-cup']);
    $stage = competitionGeneratedStage($competition);
    $match = competitionMatchAt($stage, 1, 1);
    $match->forceFill(['announced_at' => now(), 'state' => 'scheduled'])->save();
    $heard = competitionApiHeard();

    $this->postJson(competitionApiPath("competitions/{$competition->getKey()}:cancel"), [], apiHeaders($secret))
        ->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.entrantCount', 4)->assertJsonPath('data.stageGenerated', true);

    expect($competition->refresh()->status)->toBe(CompetitionStatus::Cancelled)
        ->and(Entrant::withoutBrandScope()->where('competition_id', $competition->getKey())->count())->toBe(4)
        ->and($match->refresh()->announced_at)->toBeNull()
        ->and($heard->getArrayCopy())->toContain('CompetitionCancelled', 'MatchCancelled', 'CompetitionPlanningRecorded')
        ->and($sent)->toHaveCount(0);
    Mail::assertNothingSent();
});

it('does not mail anyone when a competition is created, updated, published or unpublished into an open signup window', function (): void {
    ['secret' => $secret, 'eventId' => $eventId, 'discipline' => $discipline] = competitionApiWorld();
    $sent = competitionApiMessageRecorder();
    Mail::fake();
    $headers = apiHeaders($secret);
    $window = ['signupOpensAt' => now()->subDay()->toIso8601String(), 'signupClosesAt' => now()->addHours(5)->toIso8601String()];

    $id = $this->postJson(competitionApiPath('competitions'), competitionApiBody($eventId, $discipline->getKey(), $window), $headers)->assertCreated()->json('data.id');
    $this->putJson(competitionApiPath("competitions/{$id}"), competitionApiBody($eventId, $discipline->getKey(), [...$window, 'name' => 'Renamed']), $headers)->assertOk();
    // The window is open and closes within a day: this is the case that opens signup (`SignupOpened`).
    $this->postJson(competitionApiPath("competitions/{$id}:publish"), [], $headers)->assertOk();
    expect(Competition::withoutBrandScope()->sole()->signup_opened_at)->not->toBeNull();
    $this->postJson(competitionApiPath("competitions/{$id}:unpublish"), [], $headers)->assertOk();

    expect($sent)->toHaveCount(0);
    Mail::assertNothingSent();
});

it('replaces the whole prize list, drops what is not named and reads it back in order', function (): void {
    ['secret' => $secret, 'eventId' => $eventId] = competitionApiWorld();
    $competition = competitionApiDraft($eventId, CompetitionStatus::Published);
    $path = competitionApiPath("competitions/{$competition->getKey()}/prizes");
    $headers = apiHeaders($secret);

    $this->getJson($path, $headers)->assertOk()->assertJsonPath('data.prizes', []);

    $this->putJson($path, ['prizes' => [['placement' => '1st', 'prize' => 'Trophy'], ['placement' => '2nd', 'prize' => 'Voucher', 'description' => '50 EUR']]], $headers)
        ->assertOk()->assertJsonPath('data.prizes.0.placement', '1st')->assertJsonPath('data.prizes.1.description', '50 EUR');

    $this->putJson($path, ['prizes' => [['placement' => '1st', 'prize' => 'Big trophy']]], $headers)
        ->assertOk()->assertJsonCount(1, 'data.prizes')->assertJsonPath('data.prizes.0.prize', 'Big trophy');
    expect(CompetitionPrize::withoutBrandScope()->where('competition_id', $competition->getKey())->count())->toBe(1);

    $this->getJson($path, $headers)->assertOk()->assertJsonCount(1, 'data.prizes');
    $this->putJson($path, ['prizes' => []], $headers)->assertOk()->assertJsonPath('data.prizes', []);
    expect(competitionApiAudited())->toBe(['competition.prizes-saved', 'competition.prizes-saved', 'competition.prizes-saved']);
});

it('refuses prizes the console refuses: too many, a sponsor the brand does not offer, an object-shaped body', function (): void {
    ['secret' => $secret, 'eventId' => $eventId] = competitionApiWorld();
    $competition = competitionApiDraft($eventId, CompetitionStatus::Published);
    $path = competitionApiPath("competitions/{$competition->getKey()}/prizes");
    $headers = apiHeaders($secret);

    $this->putJson($path, ['prizes' => [['placement' => '1st', 'prize' => 'Trophy']]], $headers)->assertOk();

    $this->putJson($path, ['prizes' => array_fill(0, 31, ['placement' => '1st', 'prize' => 'x'])], $headers)->assertStatus(422)->assertJsonValidationErrors('prizes');
    $this->putJson($path, ['prizes' => [['placement' => '1st', 'prize' => 'x', 'sponsorId' => '01HZZZZZZZZZZZZZZZZZZZZZZZ']]], $headers)->assertStatus(422)->assertJsonValidationErrors('prizes.0.sponsorId');
    $this->putJson($path, ['prizes' => ['a' => ['placement' => '1st', 'prize' => 'x']]], $headers)->assertStatus(422)->assertJsonValidationErrors('prizes');
    $this->putJson($path, [], $headers)->assertStatus(422);

    // Every refusal left the saved list as it was.
    expect(CompetitionPrize::withoutBrandScope()->where('competition_id', $competition->getKey())->pluck('prize')->all())->toBe(['Trophy']);
});

it('refuses every write without the capability, and writes nothing', function (): void {
    ['secret' => $secret, 'eventId' => $eventId, 'discipline' => $discipline] = competitionApiWorld(['competition.view-competitions']);
    $competition = competitionApiDraft($eventId);
    $id = $competition->getKey();
    $headers = apiHeaders($secret);
    $before = [Competition::withoutBrandScope()->count(), Discipline::withoutBrandScope()->count()];

    $this->postJson(competitionApiPath('competitions'), competitionApiBody($eventId, $discipline->getKey(), ['slug' => 'new']), $headers)->assertForbidden();
    $this->putJson(competitionApiPath("competitions/{$id}"), competitionApiBody($eventId, $discipline->getKey(), ['name' => 'Hijacked']), $headers)->assertForbidden();
    foreach (['publish', 'unpublish', 'cancel'] as $arrow) {
        $this->postJson(competitionApiPath("competitions/{$id}:{$arrow}"), [], $headers)->assertForbidden();
    }
    $this->putJson(competitionApiPath("competitions/{$id}/prizes"), ['prizes' => [['placement' => '1st', 'prize' => 'x']]], $headers)->assertForbidden();
    $this->postJson(competitionApiPath('disciplines'), competitionApiDisciplineBody(), $headers)->assertForbidden();
    $this->putJson(competitionApiPath("disciplines/{$discipline->getKey()}"), competitionApiDisciplineBody(), $headers)->assertForbidden();
    $this->getJson(competitionApiPath('disciplines'), $headers)->assertForbidden();

    // Reading competitions is what the role allows.
    $this->getJson(competitionApiPath('competitions'), $headers)->assertOk();
    $this->getJson(competitionApiPath("competitions/{$id}/prizes"), $headers)->assertOk();

    expect([Competition::withoutBrandScope()->count(), Discipline::withoutBrandScope()->count()])->toBe($before)
        ->and($competition->refresh()->name)->toBe('Main Cup')
        ->and($competition->status)->toBe(CompetitionStatus::Draft)
        ->and(CompetitionPrize::withoutBrandScope()->count())->toBe(0)
        ->and(competitionApiAudited())->toBe([]);
});

it('refuses a token that holds no competition capability at all', function (): void {
    ['secret' => $secret] = competitionApiWorld(['platform.view-brands']);
    $headers = apiHeaders($secret);

    $this->getJson(competitionApiPath('competitions'), $headers)->assertForbidden();
    $this->getJson(competitionApiPath('disciplines'), $headers)->assertForbidden();
});

it('answers 403 on every endpoint of a brand that has Competition off, and writes nothing', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'eventId' => $eventId, 'discipline' => $discipline] = competitionApiWorld();
    $competition = competitionApiDraft($eventId);
    $id = $competition->getKey();
    Feature::for($brand)->deactivate(app(ModuleGate::class)->featureName('competition'));
    $headers = apiHeaders($secret);

    $this->getJson(competitionApiPath('competitions'), $headers)->assertForbidden();
    $this->getJson(competitionApiPath("competitions/{$id}"), $headers)->assertForbidden();
    $this->getJson(competitionApiPath("competitions/{$id}/prizes"), $headers)->assertForbidden();
    $this->getJson(competitionApiPath('disciplines'), $headers)->assertForbidden();
    $this->postJson(competitionApiPath('competitions'), competitionApiBody($eventId, $discipline->getKey(), ['slug' => 'new']), $headers)->assertForbidden();
    $this->putJson(competitionApiPath("competitions/{$id}"), competitionApiBody($eventId, $discipline->getKey(), ['name' => 'Hijacked']), $headers)->assertForbidden();
    $this->postJson(competitionApiPath("competitions/{$id}:publish"), [], $headers)->assertForbidden();
    $this->postJson(competitionApiPath("competitions/{$id}:cancel"), [], $headers)->assertForbidden();
    $this->putJson(competitionApiPath("competitions/{$id}/prizes"), ['prizes' => [['placement' => '1st', 'prize' => 'x']]], $headers)->assertForbidden();
    $this->postJson(competitionApiPath('disciplines'), competitionApiDisciplineBody(), $headers)->assertForbidden();
    $this->putJson(competitionApiPath("disciplines/{$discipline->getKey()}"), competitionApiDisciplineBody(), $headers)->assertForbidden();

    expect(Competition::withoutBrandScope()->count())->toBe(1)
        ->and($competition->refresh()->status)->toBe(CompetitionStatus::Draft)
        ->and($competition->name)->toBe('Main Cup')
        ->and(Discipline::withoutBrandScope()->count())->toBe(1)
        ->and(CompetitionPrize::withoutBrandScope()->count())->toBe(0);
});

it('cannot reach another brand\'s competition or discipline, by path, by body or in a list', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'eventId' => $eventId, 'discipline' => $discipline, 'operator' => $operator] = competitionApiWorld();
    $other = competitionApiOtherBrand($operator);
    app(BrandContext::class)->set($other['brand']);
    $foreign = competitionApiDraft($other['eventId'], attributes: ['name' => 'Foreign Cup', 'slug' => 'foreign']);
    app(BrandContext::class)->set($brand);
    competitionApiDraft($eventId);
    $headers = apiHeaders($secret);
    $id = $foreign->getKey();

    $this->getJson(competitionApiPath("competitions/{$id}"), $headers)->assertNotFound();
    $this->getJson(competitionApiPath("competitions/{$id}/prizes"), $headers)->assertNotFound();
    $this->putJson(competitionApiPath("competitions/{$id}"), competitionApiBody($eventId, $discipline->getKey(), ['name' => 'Hijacked']), $headers)->assertNotFound();
    $this->putJson(competitionApiPath("competitions/{$id}/prizes"), ['prizes' => [['placement' => '1st', 'prize' => 'x']]], $headers)->assertNotFound();
    foreach (['publish', 'unpublish', 'cancel'] as $arrow) {
        $this->postJson(competitionApiPath("competitions/{$id}:{$arrow}"), [], $headers)->assertNotFound();
    }
    $this->putJson(competitionApiPath("disciplines/{$other['discipline']->getKey()}"), competitionApiDisciplineBody(), $headers)->assertNotFound();
    $this->getJson(competitionApiPath('competitions/not-a-ulid'), $headers)->assertNotFound();

    $names = collect($this->getJson(competitionApiPath('competitions'), $headers)->assertOk()->json('data'))->pluck('name')->all();
    $disciplines = collect($this->getJson(competitionApiPath('disciplines'), $headers)->assertOk()->json('data'))->pluck('name')->all();
    expect($names)->toBe(['Main Cup'])->and($disciplines)->toBe(['Rocket Cars']);

    // The other brand's slug is the other brand's: the path says which brand answers.
    $this->getJson(competitionApiPath('competitions', 'other'), $headers)->assertOk()->assertJsonPath('data.0.name', 'Foreign Cup');

    expect($foreign->refresh()->name)->toBe('Foreign Cup')
        ->and($foreign->status)->toBe(CompetitionStatus::Draft)
        ->and(Discipline::withoutBrandScope()->where('name', 'Pinball')->count())->toBe(1);
});

it('runs every write dry: the database, the audit trail and every listener stay as they were', function (): void {
    ['secret' => $secret, 'eventId' => $eventId, 'discipline' => $discipline] = competitionApiWorld();
    $draft = competitionApiDraft($eventId);
    $published = competitionApiDraft($eventId, CompetitionStatus::Published, ['name' => 'Live Cup', 'slug' => 'live']);
    $sent = competitionApiMessageRecorder();
    $headers = apiHeaders($secret);
    $snapshot = fn (): array => [
        'competitions' => DB::table('competitions')->orderBy('id')->get()->toArray(),
        'stages' => DB::table('competition_stages')->count(),
        'disciplines' => DB::table('disciplines')->orderBy('id')->get()->toArray(),
        'prizes' => DB::table('competition_prizes')->count(),
        'audit' => DB::table('audit_log_entries')->count(),
        'summaries' => DB::table('sponsoring_competition_summaries')->orderBy('competition_id')->get()->toArray(),
        'programme' => DB::table('agenda_competitions')->orderBy('id')->get()->toArray(),
    ];
    $before = $snapshot();
    $heard = competitionApiHeard();
    $dry = '?dryRun=true';

    $this->postJson(competitionApiPath("disciplines{$dry}"), competitionApiDisciplineBody(), $headers)->assertCreated()->assertHeader('Konventix-Dry-Run', 'true');
    $this->putJson(competitionApiPath("disciplines/{$discipline->getKey()}{$dry}"), competitionApiDisciplineBody(['slug' => 'rocket-cars', 'teamSize' => $discipline->team_size]), $headers)->assertOk()->assertJsonPath('data.name', 'Pinball');
    $this->postJson(competitionApiPath("competitions{$dry}"), competitionApiBody($eventId, $discipline->getKey(), ['slug' => 'fresh', 'startsAt' => '2026-11-21T14:00:00+00:00']), $headers)->assertCreated()->assertHeader('Konventix-Dry-Run', 'true');
    $this->putJson(competitionApiPath("competitions/{$published->getKey()}{$dry}"), competitionApiBody($eventId, $discipline->getKey(), ['slug' => 'renamed', 'name' => 'Renamed Cup', 'startsAt' => '2026-11-22T14:00:00+00:00']), $headers)->assertOk()->assertJsonPath('data.name', 'Renamed Cup');
    $this->postJson(competitionApiPath("competitions/{$draft->getKey()}:publish{$dry}"), [], $headers)->assertOk()->assertJsonPath('data.status', 'published');
    $this->postJson(competitionApiPath("competitions/{$published->getKey()}:unpublish{$dry}"), [], $headers)->assertOk()->assertJsonPath('data.status', 'draft');
    $this->postJson(competitionApiPath("competitions/{$published->getKey()}:cancel{$dry}"), [], $headers)->assertOk()->assertJsonPath('data.status', 'cancelled');
    $this->putJson(competitionApiPath("competitions/{$published->getKey()}/prizes{$dry}"), ['prizes' => [['placement' => '1st', 'prize' => 'Trophy']]], $headers)->assertOk()->assertJsonCount(1, 'data.prizes');

    expect($snapshot())->toEqual($before)
        ->and($heard->getArrayCopy())->toBe([])
        ->and($sent)->toHaveCount(0);

    // The same calls for real are heard, so the empty list above is not blindness.
    $this->postJson(competitionApiPath("competitions/{$draft->getKey()}:publish"), [], $headers)->assertOk();
    $this->postJson(competitionApiPath("competitions/{$published->getKey()}:cancel"), [], $headers)->assertOk();
    $this->postJson(competitionApiPath('competitions'), competitionApiBody($eventId, $discipline->getKey(), ['slug' => 'fresh']), $headers)->assertCreated();

    expect($heard->getArrayCopy())->toContain('CompetitionPublished', 'CompetitionCancelled', 'CompetitionCreated', 'CompetitionPlanningRecorded')
        ->and($snapshot()['audit'])->toBe($before['audit'] + 3);
});

it('leaves a dry run of a refused write as it was, too', function (): void {
    ['secret' => $secret, 'eventId' => $eventId, 'discipline' => $discipline] = competitionApiWorld();
    $competition = competitionApiDraft($eventId, CompetitionStatus::Cancelled);
    $heard = competitionApiHeard();

    $this->postJson(competitionApiPath("competitions/{$competition->getKey()}:publish?dryRun=true"), [], apiHeaders($secret))
        ->assertStatus(409)->assertHeader('Konventix-Dry-Run', 'true');
    $this->postJson(competitionApiPath('competitions?dryRun=true'), competitionApiBody($eventId, $discipline->getKey(), ['stageFormat' => 'curling']), apiHeaders($secret))
        ->assertStatus(422)->assertHeader('Konventix-Dry-Run', 'true');

    expect($competition->refresh()->status)->toBe(CompetitionStatus::Cancelled)
        ->and($heard->getArrayCopy())->toBe([])
        ->and(Competition::withoutBrandScope()->count())->toBe(1);
});

it('leaves one audit entry for every write, naming the token and the subject, and none for a read or a refusal', function (): void {
    ['secret' => $secret, 'eventId' => $eventId, 'discipline' => $discipline] = competitionApiWorld();
    $headers = apiHeaders($secret);

    $id = $this->postJson(competitionApiPath('competitions'), competitionApiBody($eventId, $discipline->getKey()), $headers)->assertCreated()->json('data.id');
    $this->getJson(competitionApiPath("competitions/{$id}"), $headers)->assertOk();
    $this->getJson(competitionApiPath('competitions'), $headers)->assertOk();
    $this->postJson(competitionApiPath("competitions/{$id}:unpublish"), [], $headers)->assertStatus(409);
    $this->postJson(competitionApiPath("competitions/{$id}:publish"), [], $headers)->assertOk();
    $this->postJson(competitionApiPath("competitions/{$id}:cancel"), [], $headers)->assertOk();

    $entries = DB::table('audit_log_entries')->where('action', 'like', 'competition.%')->orderBy('occurred_at')->orderBy('id')->get();
    expect($entries->pluck('action')->all())->toBe(['competition.created', 'competition.published', 'competition.cancelled'])
        ->and($entries->pluck('subject_id')->unique()->all())->toBe([$id])
        ->and($entries->pluck('actor_type')->unique()->all())->toBe(['api_token'])
        ->and(json_decode((string) $entries->last()->context, true))->toMatchArray(['from' => 'published']);
});

it('opens no endpoint of the tournament desk or of the entrant desk beyond the list, the add and the Swiss round pairing (#687, #792)', function (): void {
    $names = collect(Route::getRoutes()->getRoutes())->map(fn ($route): string => (string) $route->getName())->filter(fn (string $name): bool => str_starts_with($name, 'api.v1.competition.'))->sort()->values()->all();

    expect($names)->toBe([
        'api.v1.competition.competitions.cancel', 'api.v1.competition.competitions.close-signup', 'api.v1.competition.competitions.finish', 'api.v1.competition.competitions.index',
        'api.v1.competition.competitions.publish', 'api.v1.competition.competitions.reopen-signup', 'api.v1.competition.competitions.show',
        'api.v1.competition.competitions.start', 'api.v1.competition.competitions.store', 'api.v1.competition.competitions.unpublish',
        'api.v1.competition.competitions.update', 'api.v1.competition.disciplines.index', 'api.v1.competition.disciplines.store',
        'api.v1.competition.disciplines.update', 'api.v1.competition.entrants.index', 'api.v1.competition.entrants.store', 'api.v1.competition.pauses.destroy', 'api.v1.competition.pauses.index',
        'api.v1.competition.pauses.store', 'api.v1.competition.pauses.update', 'api.v1.competition.prizes.show',
        'api.v1.competition.prizes.update', 'api.v1.competition.stages.destroy', 'api.v1.competition.stages.index',
        'api.v1.competition.stages.pair-next-round', 'api.v1.competition.stages.plan', 'api.v1.competition.stages.store', 'api.v1.competition.stages.update',
    ]);
});

it('lists the disciplines for a person who manages competitions but not disciplines, and still refuses them the writes (#666)', function (): void {
    ['secret' => $secret, 'discipline' => $discipline] = competitionApiWorld(['competition.manage-competitions']);
    $headers = apiHeaders($secret);

    $this->getJson(competitionApiPath('disciplines'), $headers)->assertOk()->assertJsonPath('meta.count', 1)->assertJsonPath('data.0.id', $discipline->getKey());
    $this->getJson(competitionApiPath('disciplines?search=rocket'), $headers)->assertOk()->assertJsonPath('meta.count', 1);
    $this->getJson(competitionApiPath('disciplines?search=zzz'), $headers)->assertOk()->assertJsonPath('meta.count', 0);

    $this->postJson(competitionApiPath('disciplines'), competitionApiDisciplineBody(), $headers)->assertForbidden();
    $this->putJson(competitionApiPath("disciplines/{$discipline->getKey()}"), competitionApiDisciplineBody(), $headers)->assertForbidden();
});

it('lists the disciplines for a person who manages disciplines only', function (): void {
    ['secret' => $secret] = competitionApiWorld(['competition.manage-disciplines']);

    $this->getJson(competitionApiPath('disciplines'), apiHeaders($secret))->assertOk()->assertJsonPath('meta.count', 1);
});
