<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Konventix\Competition\Actions\ConfirmMatchResult;
use Konventix\Competition\Actions\ConfirmServerResult;
use Konventix\Competition\Actions\DisputeMatchResult;
use Konventix\Competition\Actions\ReportMatchResult;
use Konventix\Competition\Actions\StartMatch;
use Konventix\Competition\Actions\StoreProofImage;
use Konventix\Competition\Actions\SubmitScoreEntry;
use Konventix\Competition\Data\MatchReportData;
use Konventix\Competition\Data\ScoreEntryData;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Enums\ProofPolicy;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\ScoreEntry;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Queries\MySideQuery;
use Konventix\Competition\Queries\PublicEventQuery;
use Konventix\Competition\Queries\PublicMatchesQuery;
use Konventix\Event\Events\EventCreated;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;

/**
 * ADR-0015 step 4 (addendum R23, R24, R27, §8 #3): a match's sides speak for
 * it — start, report, confirm, confirm the server's result, dispute, prove —
 * and nobody else; a leaderboard score is the entrant's roster's or the
 * desk's; the public pages read through Queries. Helpers prefixed
 * `compMatchAuth` (Pest helpers are process-global).
 *
 * @return array{competition: Competition, match: CompetitionMatch, entrantA: Entrant, entrantB: Entrant, sideA: User, sideB: User}
 */
function compMatchAuthWorld(Brand $brand, string $mode = 'off'): array
{
    ['competition' => $competition, 'match' => $match, 'sides' => $sides, 'members' => $members] = serverResultMatch($brand, ['event_id' => competitionPublicEvent((string) $brand->getKey())], $mode);

    return [
        'competition' => $competition,
        'match' => $match,
        'entrantA' => Entrant::query()->findOrFail($sides[1]),
        'entrantB' => Entrant::query()->findOrFail($sides[2]),
        'sideA' => User::factory()->create(['id' => $members[$sides[1]]]),
        'sideB' => User::factory()->create(['id' => $members[$sides[2]]]),
    ];
}

it('refuses each match write to a person who is on no side, audited and logged, and writes nothing', function (): void {
    $brand = $this->withBrand();
    $world = compMatchAuthWorld($brand);
    $stranger = (string) Str::ulid();
    $report = new MatchReportData(scores: [1 => 16, 2 => 9]);
    $stage = Stage::factory()->leaderboard()->create(['competition_id' => $world['competition']->id, 'sequence' => 2]);

    foreach ([
        [StartMatch::class, [$world['match'], $stranger]],
        [ReportMatchResult::class, [$world['match'], $world['entrantA'], $report, $stranger]],
        [ConfirmMatchResult::class, [$world['match'], $world['entrantB'], $stranger]],
        [ConfirmServerResult::class, [$world['match'], $world['entrantB'], $stranger]],
        [DisputeMatchResult::class, [$world['match'], $world['entrantB'], 'Falsch', $stranger]],
        [SubmitScoreEntry::class, [$stage, $world['entrantA'], new ScoreEntryData(value: 10.0), $stranger]],
        [StoreProofImage::class, [$world['competition'], $world['entrantA'], UploadedFile::fake()->image('x.png'), $stranger]],
    ] as [$action, $arguments]) {
        competitionAssertDenied($action, ...$arguments);
    }

    expect($world['match']->refresh()->state)->toBe(MatchState::Scheduled)
        ->and($world['match']->reported_at)->toBeNull()
        ->and($world['match']->disputed_at)->toBeNull()
        ->and(ScoreEntry::query()->count())->toBe(0);
});

it('refuses a side-B roster member speaking for entrant A', function (): void {
    $brand = $this->withBrand();
    $world = compMatchAuthWorld($brand);
    $sideB = (string) $world['sideB']->getKey();
    $report = new MatchReportData(scores: [1 => 16, 2 => 9]);

    Log::spy();
    $this->actingAs($world['sideB']);

    foreach ([
        [ReportMatchResult::class, [$world['match'], $world['entrantA'], $report, $sideB]],
        [ConfirmMatchResult::class, [$world['match'], $world['entrantA'], $sideB]],
        [DisputeMatchResult::class, [$world['match'], $world['entrantA'], 'Falsch', $sideB]],
    ] as [$action, $arguments]) {
        expect(fn () => app(ActionDispatcher::class)->dispatch($action, ...$arguments))->toThrow(AuthorizationDenied::class);

        $audit = DB::table('audit_log_entries')
            ->where('action', 'authorization.denied')
            ->where('actor_id', $sideB)
            ->get()
            ->first(fn (object $row): bool => (json_decode((string) $row->context, true)['action'] ?? null) === $action);

        expect($audit)->not->toBeNull();
        assertAuthorizationDeniedLogged($action);
    }

    expect($world['match']->refresh()->reported_at)->toBeNull()
        ->and($world['match']->disputed_at)->toBeNull();
});

it('lets the two sides start, report and confirm a match through the dispatcher', function (): void {
    $brand = $this->withBrand();
    $world = compMatchAuthWorld($brand);
    $dispatcher = app(ActionDispatcher::class);

    $this->actingAs($world['sideA']);
    expect($dispatcher->dispatch(StartMatch::class, $world['match'], (string) $world['sideA']->getKey())->state)->toBe(MatchState::Live);
    $dispatcher->dispatch(ReportMatchResult::class, $world['match']->refresh(), $world['entrantA'], new MatchReportData(scores: [1 => 16, 2 => 9]), (string) $world['sideA']->getKey());

    $this->actingAs($world['sideB']);
    $dispatcher->dispatch(ConfirmMatchResult::class, $world['match']->refresh(), $world['entrantB'], (string) $world['sideB']->getKey());

    expect($world['match']->refresh()->state)->toBe(MatchState::Finished);
});

it('lets a side dispute a reported result', function (): void {
    $brand = $this->withBrand();
    $world = compMatchAuthWorld($brand);
    $dispatcher = app(ActionDispatcher::class);

    $this->actingAs($world['sideA']);
    $dispatcher->dispatch(ReportMatchResult::class, $world['match'], $world['entrantA'], new MatchReportData(scores: [1 => 16, 2 => 9]), (string) $world['sideA']->getKey());

    $this->actingAs($world['sideB']);
    $dispatcher->dispatch(DisputeMatchResult::class, $world['match']->refresh(), $world['entrantB'], 'Das war 9:16.', (string) $world['sideB']->getKey());

    expect($world['match']->refresh()->isDisputed())->toBeTrue();
});

it('lets a side confirm the game server\'s pending result', function (): void {
    $brand = $this->withBrand();
    $world = compMatchAuthWorld($brand, 'sides_confirm');
    event(serverResultReported($world['match'], [$world['entrantA']->id => 2, $world['entrantB']->id => 0], $world['entrantA']->id));

    $this->actingAs($world['sideA']);
    app(ActionDispatcher::class)->dispatch(ConfirmServerResult::class, $world['match']->refresh(), $world['entrantA'], (string) $world['sideA']->getKey());

    expect(serverResultPending($world['match'])?->confirmed_positions)->toBe([1 => $world['entrantA']->id]);
});

it('refuses a player of another entrant speaking for a side they are not on', function (): void {
    $brand = $this->withBrand();
    $world = compMatchAuthWorld($brand);
    $spectator = competitionRoomEntrant($world['competition']);

    $this->actingAs($spectator);

    expect(fn () => app(ActionDispatcher::class)->dispatch(ReportMatchResult::class, $world['match'], $world['entrantA'], new MatchReportData(scores: [1 => 16, 2 => 9]), (string) $spectator->getKey()))
        ->toThrow(AuthorizationDenied::class)
        ->and(fn () => app(ActionDispatcher::class)->dispatch(StartMatch::class, $world['match'], (string) $spectator->getKey()))
        ->toThrow(AuthorizationDenied::class);
});

it('takes a leaderboard score from the entrant\'s roster, and from the desk as organizer only on the console', function (): void {
    [$operator, $admin] = competitionOperator(['platform.access-admin', 'competition.view-competitions', 'competition.record-results']);
    $brand = $this->withBrand(Brand::factory()->for($operator)->create());
    $this->activateModule('competition', $brand);
    $competition = Competition::factory()->create(['result_submission_mode' => 'participants', 'status' => CompetitionStatus::Running]);
    $team = CompetitionTeam::factory()->forEvent($competition->event_id)->create();
    $entrant = Entrant::factory()->create(['competition_id' => $competition->id, 'competition_team_id' => $team->id]);
    $stage = Stage::factory()->leaderboard()->create(['competition_id' => $competition->id]);
    $player = competitionProofMember($entrant);
    $dispatcher = app(ActionDispatcher::class);

    $this->actingAs($player);
    $entry = $dispatcher->dispatch(SubmitScoreEntry::class, $stage, $entrant, new ScoreEntryData(value: 12.0), (string) $player->getKey());
    expect($entry->verified_at)->toBeNull();
    expect(fn () => $dispatcher->dispatch(SubmitScoreEntry::class, $stage, $entrant, new ScoreEntryData(value: 13.0), (string) $player->getKey(), true))
        ->toThrow(AuthorizationDenied::class);

    app(BrandContext::class)->forget();
    competitionConsoleSignIn($operator, $admin);
    $desk = $dispatcher->dispatch(SubmitScoreEntry::class, $stage->refresh(), $entrant->refresh(), new ScoreEntryData(value: 14.0), (string) $admin->getKey(), true);
    expect($desk->verified_at)->not->toBeNull();
});

it('lets the desk start a match on the console and holds a brand user to their brand', function (): void {
    [$operator, $admin] = competitionOperator(['platform.access-admin', 'competition.view-competitions', 'competition.manage-schedule']);
    $a = Brand::factory()->for($operator)->create();
    $b = Brand::factory()->for($operator)->create();
    $this->withBrand($a);
    $mine = compMatchAuthWorld($a);
    $this->withBrand($b);
    $theirs = compMatchAuthWorld($b);
    app(BrandContext::class)->forget();

    competitionConsoleSignIn($operator, $admin);
    expect(app(ActionDispatcher::class)->dispatch(StartMatch::class, $mine['match'], (string) $admin->getKey())->state)->toBe(MatchState::Live);

    $user = brandConsoleUser($a, ['platform.access-admin', 'competition.view-competitions', 'competition.manage-schedule']);
    competitionConsoleSignIn($operator, $user, (string) $a->getKey());
    expect(fn () => app(ActionDispatcher::class)->dispatch(StartMatch::class, $theirs['match'], (string) $user->getKey()))
        ->toThrow(ModelNotFoundException::class);
});

it('stores a proof for a roster member and answers an entrant of another team with 404', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    Storage::fake('media');
    [$competition, $field] = competitionFieldWithRosters(2, [
        'proof_policy' => ProofPolicy::Optional,
        'event_id' => competitionPublicEvent((string) $brand->getKey()),
    ]);
    $player = competitionProofMember($field[0]);

    $this->actingAs($player)
        ->postJson('/tournaments/'.$competition->id.'/proofs', [
            'entrant_id' => $field[0]->id,
            'file' => UploadedFile::fake()->image('scoreboard.png'),
        ])
        ->assertCreated();

    $this->actingAs($player)
        ->postJson('/tournaments/'.$competition->id.'/proofs', [
            'entrant_id' => $field[1]->id,
            'file' => UploadedFile::fake()->image('scoreboard.png'),
        ])
        ->assertNotFound();
});

it('reads the public event, the public matches and the viewer\'s side through Queries', function (): void {
    $brand = $this->withBrand();
    $world = compMatchAuthWorld($brand);
    $draftEventId = (string) Str::ulid();
    event(new EventCreated(
        eventId: $draftEventId,
        brandId: (string) $brand->getKey(),
        slug: 'entwurf',
        name: 'Entwurf',
        startsAt: '2026-11-20 10:00:00',
        endsAt: '2026-11-22 18:00:00',
        timezone: 'Europe/Berlin',
        predecessorEventId: null,
    ));
    $guest = app(ActionDispatcher::class)->as(Actor::system('competition:public'));

    expect($guest->query(PublicEventQuery::class)->pluck('event_id')->all())->toBe([$world['competition']->event_id])
        ->and($guest->query(PublicMatchesQuery::class)->whereKey($world['match']->id)->exists())->toBeTrue();

    $this->actingAs($world['sideB']);
    expect(app(ActionDispatcher::class)->query(MySideQuery::class, $world['match'])->pluck('id')->all())->toBe([$world['entrantB']->id]);

    $this->actingAs(User::factory()->create());
    expect(app(ActionDispatcher::class)->query(MySideQuery::class, $world['match'])->count())->toBe(0);

    $world['competition']->forceFill(['status' => CompetitionStatus::Draft])->save();
    expect($guest->query(PublicMatchesQuery::class)->whereKey($world['match']->id)->exists())->toBeFalse();
});
