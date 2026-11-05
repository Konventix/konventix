<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Database\Seeders\Demo\Showcase\Competition\ShowcaseCompetitions;
use Database\Seeders\Demo\Showcase\Competition\ShowcaseEntries;
use Database\Seeders\Demo\Showcase\Competition\ShowcaseGameCatalogue;
use Database\Seeders\Demo\Showcase\Competition\ShowcaseSponsors;
use Database\Seeders\Demo\Showcase\Persona;
use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcasePeopleSeeder;
use Database\Seeders\Demo\Showcase\ShowcasePhase;
use Database\Seeders\Demo\Showcase\ShowcaseSlice;
use Database\Seeders\Demo\Showcase\ShowcaseStage;
use Database\Seeders\Demo\Showcase\Slices\ShowcaseAdmissionSlice;
use Database\Seeders\Demo\Showcase\Slices\ShowcaseFloorSlice;
use Database\Seeders\Demo\Showcase\Slices\ShowcaseOperationsSlice;
use Database\Seeders\Demo\Showcase\Slices\ShowcaseProgrammeSlice;
use Database\Seeders\Demo\Showcase\Slices\ShowcaseTicketingSlice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Konventix\Admission\Models\Admission;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Enums\StageEntrySource;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionInterest;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\CompetitionPause;
use Konventix\Competition\Models\CompetitionPrize;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\MatchResultReport;
use Konventix\Competition\Models\MatchServer;
use Konventix\Competition\Models\PlayCall;
use Konventix\Competition\Models\ScoreEntry;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Models\Standing;
use Konventix\Competition\Seeding\PreviousStageField;
use Konventix\Event\Models\Event;
use Konventix\GameOps\Enums\DeploymentProvider;
use Konventix\GameOps\Enums\FailureReason;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\GameOpsConnection;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Models\StaticServer;
use Konventix\Identity\Models\User;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\MediaItem;
use Konventix\Sponsoring\Models\CompetitionSponsor;
use Konventix\Sponsoring\Models\EventSponsor;
use Konventix\Sponsoring\Models\Sponsor;

/*
 * The showcase's tournaments, GameOps and sponsors (#638): one seed for the
 * whole file. On this branch the Ticketing and Admission slices are still
 * stubs, so the seed runs with a stand-in for the Admission slice that
 * hands out what those two will: tickets held in their owner's own name
 * (the competition gate, D-CMP-40), Ben's row with co-holders. The
 * stand-in calls the real slice first and only tops up an event where no
 * ticket is held yet. Floor, Ticketing, Programme and Operations are
 * stubbed, so the stand-in's tickets are the ones the cups are played on
 * and the file pins this slice alone; ShowcaseIntegrationTest runs the
 * real slices together, on the tickets Ticketing sells.
 */
beforeEach(function (): void {
    Storage::fake(mediaDiskNameForTest());
    stubShowcaseSlicesForTest([ShowcaseFloorSlice::class, ShowcaseTicketingSlice::class, ShowcaseProgrammeSlice::class, ShowcaseOperationsSlice::class]);

    seedShowcaseOncePerFileForTest($this, before: function (): void {
        app()->instance(ShowcaseAdmissionSlice::class, competitionSliceTicketsStandInForTest(app()->build(ShowcaseAdmissionSlice::class)));
    });

    app(BrandContext::class)->set(showcaseBrandForTest());
});

/**
 * The stand-in for the ticket holders the Ticketing and Admission slices
 * seed: after the real Admission slice's `Sales`, an event without any held
 * ticket gets admissions held by STORY.md's people (personas where they
 * have tickets, then bulk members from 002 on).
 */
function competitionSliceTicketsStandInForTest(ShowcaseSlice $admission): ShowcaseSlice
{
    return new class($admission) implements ShowcaseSlice
    {
        public function __construct(private readonly ShowcaseSlice $admission) {}

        public function setUp(ShowcaseContext $context): void
        {
            $this->admission->setUp($context);
        }

        public function seed(ShowcasePhase $phase, ShowcaseEvent $event, ShowcaseContext $context): void
        {
            $this->admission->seed($phase, $event, $context);

            if ($phase !== ShowcasePhase::Sales || Admission::query()->where('event_id', $event->event->getKey())->whereNotNull('holder_user_id')->exists()) {
                return;
            }

            [$personas, $members, $rowMates] = match ($event->stage) {
                ShowcaseStage::Archived => [[], 12, 0],
                ShowcaseStage::Concluded => [[Persona::Anna, Persona::Ben, Persona::David], 60, 0],
                ShowcaseStage::Live => [[Persona::Anna, Persona::Ben, Persona::David], 70, 3],
                ShowcaseStage::Presale => [[Persona::Anna, Persona::Ben, Persona::David, Persona::Emil], 40, 2],
                ShowcaseStage::Cancelled => [[], 20, 0],
                default => [[], 0, 0],
            };

            $ticket = fn (User $holder, ?User $buyer = null) => Admission::factory()->assigned((string) $holder->getKey())->create([
                'event_id' => (string) $event->event->getKey(),
                'buyer_user_id' => (string) ($buyer ?? $holder)->getKey(),
            ]);

            foreach ($personas as $persona) {
                $ticket($context->persona($persona));
            }

            $pool = $context->members()->slice(1, $members + $rowMates)->values();
            $pool->take($members)->each(fn (User $member) => $ticket($member));
            $pool->slice($members)->each(fn (User $member) => $ticket($member, $context->persona(Persona::Ben)));
        }

        public function finish(ShowcaseContext $context): void
        {
            $this->admission->finish($context);
        }
    };
}

function competitionSliceEventForTest(ShowcaseStage $stage): Event
{
    $query = Event::query();

    return $stage === ShowcaseStage::Live
        ? $query->where('slug', 'like', ShowcaseStage::LIVE_SLUG_PREFIX.'%')->sole()
        : $query->where('slug', $stage->slug(now()))->sole();
}

function competitionSliceCompetitionForTest(ShowcaseStage $stage, string $slug): Competition
{
    return Competition::query()->where('event_id', competitionSliceEventForTest($stage)->getKey())->where('slug', $slug)->sole();
}

function competitionSliceEntrantForTest(Competition $competition, string $teamName): Entrant
{
    $team = CompetitionTeam::query()->where('event_id', $competition->event_id)->where('name', $teamName)->sole();

    return Entrant::query()->where('competition_id', $competition->getKey())->where('competition_team_id', $team->getKey())->sole();
}

it('catalogues CS2 with its mode, static servers on .invalid hosts and no Spawnpoint or TMT2 connection', function () {
    $game = Game::query()->where('slug', ShowcaseGameCatalogue::GAME_SLUG)->sole();
    $servers = StaticServer::query()->orderBy('name')->get();

    expect($game->engine->value)->toBe('cs2')
        ->and($game->modes()->pluck('key')->all())->toBe([ShowcaseGameCatalogue::MODE_KEY])
        ->and(GameOpsConnection::query()->count())->toBe(0)
        ->and($servers)->toHaveCount(3)
        ->and($servers->every(fn (StaticServer $server): bool => str_ends_with($server->host, '.invalid') && $server->hasSecret('rcon_password')))->toBeTrue()
        ->and($servers->firstWhere('name', ShowcaseGameCatalogue::RESERVE_SERVER)->is_enabled)->toBeFalse()
        // Nothing ever asked Spawnpoint for a server.
        ->and(Deployment::query()->where('provider', DeploymentProvider::Spawnpoint)->exists())->toBeFalse()
        ->and(MatchSession::query()->whereIn('state', [MatchSessionState::Provisioning, MatchSessionState::Configuring])->exists())->toBeFalse();

    // Competition's discipline picker learnt the game from GameOps' event.
    expect(DB::table('competition_game_catalogue')->where('brand_id', showcaseBrandForTest()->getKey())->where('game_id', $game->getKey())->exists())->toBeTrue();

    $disciplines = Discipline::query()->get()->keyBy('slug');

    expect($disciplines->keys()->sort()->values()->all())->toBe([ShowcaseGameCatalogue::CS2, ShowcaseGameCatalogue::MARIO_KART, ShowcaseGameCatalogue::ROCKET_LEAGUE, ShowcaseGameCatalogue::TIME_TRIAL])
        ->and($disciplines[ShowcaseGameCatalogue::CS2]->game_id)->toBe($game->getKey())
        ->and($disciplines[ShowcaseGameCatalogue::CS2]->game_mode)->toBe(ShowcaseGameCatalogue::MODE_KEY)
        ->and($disciplines[ShowcaseGameCatalogue::CS2]->map_pool)->toBe(ShowcaseGameCatalogue::MAP_POOL)
        // Rocket League has no engine to fake (GameEngine knows only cs2).
        ->and($disciplines[ShowcaseGameCatalogue::ROCKET_LEAGUE]->game_id)->toBeNull()
        ->and($disciplines[ShowcaseGameCatalogue::TIME_TRIAL]->team_size)->toBe(1)
        ->and($disciplines[ShowcaseGameCatalogue::MARIO_KART]->game_id)->toBeNull()
        ->and($disciplines[ShowcaseGameCatalogue::MARIO_KART]->team_size)->toBe(1);
});

it('seeds four sponsors with light and dark landscape logos, Pixelwerk inactive', function () {
    $sponsors = Sponsor::query()->orderBy('name')->get()->keyBy('name');

    expect($sponsors->keys()->all())->toBe([ShowcaseSponsors::BYTEFORGE, ShowcaseSponsors::HEXATECH, ShowcaseSponsors::NORTHWIND, ShowcaseSponsors::PIXELWERK])
        ->and($sponsors->filter->active->keys()->sort()->values()->all())->toBe([ShowcaseSponsors::BYTEFORGE, ShowcaseSponsors::HEXATECH, ShowcaseSponsors::NORTHWIND])
        ->and($sponsors->every(fn (Sponsor $sponsor): bool => $sponsor->logo_media_id !== null && $sponsor->logo_dark_media_id !== null && $sponsor->logo_media_id !== $sponsor->logo_dark_media_id))->toBeTrue()
        ->and(MediaItem::query()->whereKey($sponsors[ShowcaseSponsors::HEXATECH]->logo_media_id)->value('original_filename'))->toBe('sponsor-hexatech.png')
        ->and(MediaItem::query()->whereKey($sponsors[ShowcaseSponsors::PIXELWERK]->logo_dark_media_id)->value('original_filename'))->toBe('showcase-sponsor-pixelwerk-dark.png');
});

it('opens the presale CS2 cup for ticket-gated pre-signup with Team David, a short team, a withdrawn one and interest', function () {
    $cup = competitionSliceCompetitionForTest(ShowcaseStage::Presale, ShowcaseCompetitions::CS2_CUP_SLUG);
    $david = User::query()->where('email', Persona::David->email())->sole();

    $teamDavid = competitionSliceEntrantForTest($cup, ShowcaseEntries::TEAM_DAVID);
    $short = competitionSliceEntrantForTest($cup, ShowcaseEntries::INCOMPLETE_TEAM);
    $withdrawn = competitionSliceEntrantForTest($cup, ShowcaseEntries::WITHDRAWN_TEAM);
    $davidsTeam = CompetitionTeam::query()->findOrFail($teamDavid->competition_team_id);

    expect($cup->status)->toBe(CompetitionStatus::Published)
        ->and($cup->signupIsOpen())->toBeTrue()
        ->and($teamDavid->state)->toBe(EntrantState::Registered)
        ->and($davidsTeam->memberUserIds())->toHaveCount(5)
        ->and($davidsTeam->isCaptain((string) $david->getKey()))->toBeTrue()
        ->and(competitionSliceEntrantForTest($cup, ShowcaseEntries::BENS_CLAN)->state)->toBe(EntrantState::Registered)
        ->and($short->state)->toBe(EntrantState::Incomplete)
        ->and(CompetitionTeam::query()->findOrFail($short->competition_team_id)->memberUserIds())->toHaveCount(3)
        ->and(CompetitionTeam::query()->findOrFail($short->competition_team_id)->invite_code)->not->toBeNull()
        ->and($withdrawn->state)->toBe(EntrantState::Withdrawn)
        ->and(CompetitionInterest::query()->where('competition_id', $cup->getKey())->count())->toBe(3)
        // Each entry rests on the players' own tickets (D-CMP-39).
        ->and(DB::table('competition_entry_tickets')->where('entrant_id', $teamDavid->getKey())->count())->toBe(5)
        // Prizes, one of them sponsored, and the "Sponsored by" row.
        ->and(CompetitionPrize::query()->where('competition_id', $cup->getKey())->count())->toBe(3)
        ->and(CompetitionPrize::query()->where('competition_id', $cup->getKey())->whereNotNull('sponsor_id')->count())->toBe(1)
        ->and(CompetitionSponsor::query()->where('competition_id', $cup->getKey())->count())->toBe(2);

    // Ben captains his clan, but the tickets of his row stay free to hand
    // on: no entry locks a ticket somebody else bought for its holder.
    $bensClan = CompetitionTeam::query()->where('event_id', $cup->event_id)->where('name', ShowcaseEntries::BENS_CLAN)->sole();
    $rowMates = Admission::query()->where('event_id', $cup->event_id)->where('buyer_user_id', User::query()->where('email', Persona::Ben->email())->value('id'))->whereColumn('holder_user_id', '!=', 'buyer_user_id')->pluck('holder_user_id')->all();

    expect($bensClan->isCaptain(User::query()->where('email', Persona::Ben->email())->value('id')))->toBeTrue()
        ->and($rowMates)->toHaveCount(2)
        ->and(array_intersect($rowMates, $bensClan->memberUserIds()))->toBe([])
        ->and(DB::table('admission_locks')->whereIn('admission_id', Admission::query()->where('event_id', $cup->event_id)->whereColumn('holder_user_id', '!=', 'buyer_user_id')->select('id'))->exists())->toBeFalse();

    // Rocket League collects interest before its signup opens; the time trial is a draft.
    $rocketLeague = competitionSliceCompetitionForTest(ShowcaseStage::Presale, ShowcaseCompetitions::ROCKET_LEAGUE_SLUG);
    $timeTrial = competitionSliceCompetitionForTest(ShowcaseStage::Presale, ShowcaseCompetitions::TIME_TRIAL_SLUG);

    expect($rocketLeague->status)->toBe(CompetitionStatus::Published)
        ->and($rocketLeague->signup_opens_at->isFuture())->toBeTrue()
        ->and(CompetitionInterest::query()->where('competition_id', $rocketLeague->getKey())->count())->toBe(4)
        ->and($timeTrial->status)->toBe(CompetitionStatus::Draft);

    // The presale event's own sponsor wall: the three active sponsors.
    expect(EventSponsor::query()->where('event_id', $cup->event_id)->count())->toBe(3);
});

it('leaves the live CS2 bracket mid-play: half played, David\'s report missing, one match live on a static server', function () {
    $cup = competitionSliceCompetitionForTest(ShowcaseStage::Live, ShowcaseCompetitions::CS2_CUP_SLUG);
    $stage = Stage::query()->where('competition_id', $cup->getKey())->sole();
    $quarters = CompetitionMatch::query()->where('stage_id', $stage->getKey())->where('round', 1)->get();
    $davids = competitionSliceEntrantForTest($cup, ShowcaseEntries::TEAM_DAVID);

    expect($cup->status)->toBe(CompetitionStatus::Running)
        ->and(Entrant::query()->where('competition_id', $cup->getKey())->where('state', EntrantState::CheckedIn)->count())->toBe(8)
        ->and($quarters->where('state', MatchState::Finished))->toHaveCount(2)
        ->and($quarters->where('state', MatchState::Live))->toHaveCount(1);

    // David's quarter-final: the other side reported, David has not.
    $davidsMatch = $quarters->first(fn (CompetitionMatch $match): bool => $match->slots()->where('entrant_id', $davids->getKey())->exists());
    $reports = MatchResultReport::query()->where('competition_match_id', $davidsMatch->getKey())->get();

    expect($davidsMatch->state)->toBe(MatchState::Scheduled)
        ->and($reports)->toHaveCount(1)
        ->and($reports->first()->entrant_id)->not->toBe($davids->getKey());

    // GameOps: one session live on the static server, one waiting, David's failed.
    $sessions = MatchSession::query()->where('event_id', $cup->event_id)->get();
    $live = $sessions->firstWhere('state', MatchSessionState::Live);
    $failed = $sessions->firstWhere('state', MatchSessionState::Failed);
    $waiting = $sessions->firstWhere('state', MatchSessionState::Waiting);

    expect($sessions->where('state', MatchSessionState::Live))->toHaveCount(1)
        ->and($sessions->where('state', MatchSessionState::Waiting))->toHaveCount(1)
        ->and($sessions->where('state', MatchSessionState::Failed))->toHaveCount(1)
        ->and($sessions->where('state', MatchSessionState::Cancelled))->toHaveCount(2)
        ->and($failed->competition_match_id)->toBe($davidsMatch->getKey())
        ->and($failed->failure_reason)->toBe(FailureReason::ConfigureFailed)
        ->and($live->currentDeployment()->static_server_id)->toBe(StaticServer::query()->where('name', ShowcaseGameCatalogue::LIVE_SERVER)->value('id'))
        ->and(CompetitionMatch::query()->findOrFail($live->competition_match_id)->state)->toBe(MatchState::Live)
        ->and(MatchServer::query()->where('match_id', $live->competition_match_id)->value('connect_host'))->toBe('cs2-1.demo.konventix.invalid')
        // Competition's desk badge heard the failure.
        ->and(MatchServer::query()->where('match_id', $davidsMatch->getKey())->value('session_state'))->toBe(FailureReason::ConfigureFailed->value)
        // The waiting one is timed past the lead window: the tick would not lease it now.
        ->and($waiting->scheduled_at->isAfter(now()->addMinutes(10)))->toBeTrue()
        // Timed for tomorrow 11:00 on the event's wall clock, in the match and in the session alike.
        ->and(CompetitionMatch::query()->findOrFail($waiting->competition_match_id)->scheduled_at->setTimezone('Europe/Berlin')->format('Y-m-d H:i'))->toBe(now('Europe/Berlin')->addDay()->format('Y-m-d').' 11:00')
        ->and($waiting->scheduled_at->setTimezone('Europe/Berlin')->format('H:i'))->toBe('11:00')
        ->and(CompetitionMatch::query()->findOrFail($waiting->competition_match_id)->round)->toBe(2);

    // Two night pauses entered on the board (the agenda's are the Programme slice's).
    expect(CompetitionPause::query()->where('event_id', $cup->event_id)->whereNull('agenda_item_id')->count())->toBe(2);
});

it('plays the live Rocket League group stage with a dispute and a call to play, and the time trial with times waiting', function () {
    $rocketLeague = competitionSliceCompetitionForTest(ShowcaseStage::Live, ShowcaseCompetitions::ROCKET_LEAGUE_SLUG);
    $groups = Stage::query()->where('competition_id', $rocketLeague->getKey())->orderBy('sequence')->get();
    $matches = CompetitionMatch::query()->where('stage_id', $groups->first()->getKey())->get();

    expect($rocketLeague->status)->toBe(CompetitionStatus::Running)
        ->and($groups)->toHaveCount(2)
        ->and($groups->last()->entry_source->value)->toBe('previous_stage')
        ->and($matches)->toHaveCount(12)
        ->and($matches->where('state', MatchState::Finished))->toHaveCount(9)
        ->and($matches->filter->isDisputed())->toHaveCount(1)
        ->and(PlayCall::query()->where('stage_id', $groups->first()->getKey())->count())->toBe(1)
        ->and(Standing::query()->where('stage_id', $groups->first()->getKey())->count())->toBe(8);

    $timeTrial = competitionSliceCompetitionForTest(ShowcaseStage::Live, ShowcaseCompetitions::TIME_TRIAL_SLUG);
    $entries = ScoreEntry::query()->whereIn('entrant_id', Entrant::query()->where('competition_id', $timeTrial->getKey())->select('id'))->get();
    $anna = CompetitionTeam::query()->where('event_id', $timeTrial->event_id)->where('name', Persona::Anna->username())->sole();

    expect($timeTrial->status)->toBe(CompetitionStatus::Running)
        ->and(Entrant::query()->where('competition_id', $timeTrial->getKey())->count())->toBe(10)
        ->and($entries)->toHaveCount(9)
        ->and($entries->whereNotNull('verified_at'))->toHaveCount(7)
        ->and($entries->whereNull('verified_at')->filter(fn (ScoreEntry $entry): bool => $entry->created_at->isBefore(now()->subMinutes(30))))->toHaveCount(2)
        ->and($entries->firstWhere('entrant_id', Entrant::query()->where('competition_team_id', $anna->getKey())->value('id'))?->verified_at)->not->toBeNull();
});

it('leaves the live Mario Kart Grand Prix in its qualifier: six lobbies of four, cup four half-way, a tie the desk has to rule on', function () {
    $championship = competitionSliceCompetitionForTest(ShowcaseStage::Live, ShowcaseCompetitions::MARIO_KART_SLUG);
    $stages = Stage::query()->where('competition_id', $championship->getKey())->orderBy('sequence')->get();
    [$qualifier, $middle, $final] = [$stages[0], $stages[1], $stages[2]];

    expect($championship->name)->toBe(ShowcaseCompetitions::MARIO_KART)
        ->and($championship->description)->toContain('Gesamtpunkte')
        ->and($championship->status)->toBe(CompetitionStatus::Running)
        ->and(Discipline::query()->findOrFail($championship->discipline_id)->slug)->toBe(ShowcaseGameCatalogue::MARIO_KART)
        ->and(Entrant::query()->where('competition_id', $championship->getKey())->where('state', EntrantState::CheckedIn)->count())->toBe(24)
        ->and($stages)->toHaveCount(3)
        // 24 -> 12 (best two of six lobbies) -> 4 (lobby winners plus one fill-up).
        ->and($qualifier->format)->toBe('grand_prix')
        ->and($qualifier->isGenerated())->toBeTrue()
        ->and($qualifier->advance_count)->toBe(12)
        ->and($qualifier->settings)->toMatchArray(['lobby_size' => 4, 'races' => 4, 'result_unit' => 'cup_points', 'lobby_mode' => 'fixed', 'advance_per_lobby' => 2])
        ->and($middle->name)->toBe('Zwischenrunde')
        ->and($middle->entry_source)->toBe(StageEntrySource::PreviousStage)
        ->and($middle->advance_count)->toBe(4)
        ->and($middle->settings)->toMatchArray(['races' => 2, 'advance_per_lobby' => 1, 'advance_fill' => 1])
        ->and($final->name)->toBe('Finale')
        ->and($final->entry_source)->toBe(StageEntrySource::PreviousStage)
        ->and($final->settings)->toMatchArray(['lobby_size' => 4, 'races' => 2]);

    $races = CompetitionMatch::query()->where('stage_id', $qualifier->getKey())->get();
    $byCup = fn (int $cup) => $races->where('round', $cup);

    // Four cups in six lobbies of four; cups one to three are over, cup four is half-way.
    expect($races)->toHaveCount(24)
        ->and($byCup(1)->where('state', MatchState::Finished))->toHaveCount(6)
        ->and($byCup(3)->where('state', MatchState::Finished))->toHaveCount(6)
        ->and($byCup(4)->where('state', MatchState::Finished))->toHaveCount(2)
        ->and($byCup(4)->filter->isDisputed())->toHaveCount(1)
        ->and($byCup(4)->where('state', MatchState::Pending)->whereNotNull('reported_at')->reject->isDisputed())->toHaveCount(1);

    // The table: 24 drivers, points summed over the finished cups, lobby A's second and third level at the cut.
    $standings = Standing::query()->where('stage_id', $qualifier->getKey())->orderBy('placement')->get();
    $lobbyA = $standings->where('group', 'A')->sortBy('placement')->values();

    expect($standings)->toHaveCount(24)
        ->and($standings->pluck('group')->unique()->sort()->values()->all())->toBe(['A', 'B', 'C', 'D', 'E', 'F'])
        ->and($standings->every(fn (Standing $row): bool => $row->points > 0))->toBeTrue()
        ->and($lobbyA[1]->points)->toBe($lobbyA[2]->points)
        ->and($lobbyA[1]->placement)->toBe($lobbyA[2]->placement)
        ->and($lobbyA[0]->placement)->toBeLessThan($lobbyA[1]->placement);

    $tied = app(PreviousStageField::class)->tiedAtTheCut($qualifier);

    expect($tied)->toEqualCanonicalizing([$lobbyA[1]->entrant_id, $lobbyA[2]->entrant_id]);
});

it('finishes the past editions\' competitions with standings next to their prizes, and the ended event keeps its inactive sponsor', function () {
    $cup = competitionSliceCompetitionForTest(ShowcaseStage::Concluded, ShowcaseCompetitions::CS2_CUP_SLUG);
    $timeTrial = competitionSliceCompetitionForTest(ShowcaseStage::Concluded, ShowcaseCompetitions::TIME_TRIAL_SLUG);
    $archived = competitionSliceCompetitionForTest(ShowcaseStage::Archived, ShowcaseCompetitions::ROCKET_LEAGUE_SLUG);
    $cupStage = Stage::query()->where('competition_id', $cup->getKey())->sole();

    expect($cup->status)->toBe(CompetitionStatus::Finished)
        ->and(CompetitionMatch::query()->where('stage_id', $cupStage->getKey())->where('state', MatchState::Finished)->count())->toBe(7)
        ->and(Standing::query()->where('stage_id', $cupStage->getKey())->where('placement', 1)->count())->toBe(1)
        ->and(CompetitionPrize::query()->where('competition_id', $cup->getKey())->count())->toBe(3)
        ->and($timeTrial->status)->toBe(CompetitionStatus::Finished)
        ->and(Stage::query()->where('competition_id', $timeTrial->getKey())->value('closed_at'))->not->toBeNull()
        ->and(Standing::query()->whereIn('stage_id', Stage::query()->where('competition_id', $timeTrial->getKey())->select('id'))->count())->toBe(8)
        ->and($archived->status)->toBe(CompetitionStatus::Finished)
        ->and(Standing::query()->whereIn('stage_id', Stage::query()->where('competition_id', $archived->getKey())->select('id'))->where('placement', 1)->count())->toBe(1)
        // Played under the travelled clock: the final reads as a day of the event.
        ->and(CompetitionMatch::query()->where('stage_id', $cupStage->getKey())->where('round', 3)->value('scheduled_at')->toDateString())->toBe(CarbonImmutable::instance(competitionSliceEventForTest(ShowcaseStage::Concluded)->startsAtInstant())->addDays(2)->toDateString())
        // Every ticket lock ended with the competitions.
        ->and(DB::table('competition_entry_tickets')->whereIn('competition_id', [$cup->getKey(), $timeTrial->getKey(), $archived->getKey()])->count())->toBe(0)
        // No session of a past edition is left open.
        ->and(MatchSession::query()->where('event_id', $cup->event_id)->where('state', '!=', MatchSessionState::Cancelled)->exists())->toBeFalse();

    $wall = EventSponsor::query()->where('event_id', $cup->event_id)->pluck('sponsor_id')->all();

    expect($wall)->toHaveCount(4)
        ->and($wall)->toContain(Sponsor::query()->where('name', ShowcaseSponsors::PIXELWERK)->value('id'));
});

it('announces a cup whose signup is still ahead, and calls off the Turniertag\'s cup', function () {
    $announced = competitionSliceCompetitionForTest(ShowcaseStage::Announced, ShowcaseCompetitions::CS2_CUP_SLUG);
    $cancelled = competitionSliceCompetitionForTest(ShowcaseStage::Cancelled, ShowcaseCompetitions::CS2_CUP_SLUG);

    expect($announced->status)->toBe(CompetitionStatus::Published)
        ->and($announced->signup_opens_at->isFuture())->toBeTrue()
        ->and(Entrant::query()->where('competition_id', $announced->getKey())->count())->toBe(0)
        ->and($cancelled->status)->toBe(CompetitionStatus::Cancelled)
        ->and(Entrant::query()->where('competition_id', $cancelled->getKey())->pluck('state')->map->value->sort()->values()->all())->toBe(['incomplete', 'registered', 'registered'])
        ->and(DB::table('competition_entry_tickets')->where('competition_id', $cancelled->getKey())->count())->toBe(0)
        ->and(Competition::query()->where('event_id', competitionSliceEventForTest(ShowcaseStage::Planning)->getKey())->exists())->toBeFalse();
});

it('fills the other modules\' competition read models for the demo brand through the live events', function () {
    $brandId = showcaseBrandForTest()->getKey();
    $competitions = Competition::query()->count();
    $published = Competition::query()->where('status', '!=', CompetitionStatus::Draft)->count();

    expect($competitions)->toBe(12)
        ->and(DB::table('sponsoring_competition_summaries')->where('brand_id', $brandId)->count())->toBe($competitions)
        ->and(DB::table('agenda_competitions')->where('brand_id', $brandId)->count())->toBe($published)
        ->and(DB::table('resource_competition_entrants')->where('brand_id', $brandId)->count())->toBeGreaterThan(0)
        // Nothing of the kind for any other brand.
        ->and(Brand::query()->whereKeyNot($brandId)->get()->every(fn (Brand $brand): bool => DB::table('sponsoring_competition_summaries')->where('brand_id', $brand->getKey())->doesntExist()))->toBeTrue();
});

it('creates nothing of its own on a second run', function () {
    $counts = fn (): array => [
        Game::query()->count(),
        StaticServer::query()->count(),
        Discipline::query()->count(),
        Sponsor::query()->count(),
        MediaItem::query()->count(),
        Competition::query()->count(),
        Entrant::query()->count(),
        MatchSession::query()->count(),
    ];

    $before = $counts();

    [$exitCode] = runShowcaseSeedForTest();

    app(BrandContext::class)->set(showcaseBrandForTest());

    expect($exitCode)->toBe(0)
        ->and($counts())->toBe($before);
});

it('keeps the members the competitions are played by to the showcase accounts', function () {
    $players = DB::table('competition_team_members')->where('brand_id', showcaseBrandForTest()->getKey())->pluck('user_id')->unique();
    $emails = User::query()->whereIn('id', $players)->pluck('email');

    expect($emails->every(fn (string $email): bool => str_ends_with($email, '@'.Persona::EMAIL_DOMAIN)))->toBeTrue()
        ->and($emails)->not->toContain(ShowcasePeopleSeeder::memberEmail(1));
});

it('gives an ended live edition\'s servers back and seeds the next edition\'s sessions on them', function () {
    $previous = competitionSliceEventForTest(ShowcaseStage::Live);

    $this->travel(4)->days();

    // The stand-in was bound in the container of the file's first test.
    app()->instance(ShowcaseAdmissionSlice::class, competitionSliceTicketsStandInForTest(app()->build(ShowcaseAdmissionSlice::class)));

    [$exitCode] = runShowcaseSeedForTest();

    app(BrandContext::class)->set(showcaseBrandForTest());

    $next = Event::query()->where('slug', 'demo-lan-live-'.now('Europe/Berlin')->subDay()->format('Ymd'))->sole();
    $live = MatchSession::query()->where('event_id', $next->getKey())->where('state', MatchSessionState::Live)->sole();

    expect($exitCode)->toBe(0)
        ->and(MatchSession::query()->where('event_id', $previous->getKey())->whereNotIn('state', [MatchSessionState::Cancelled, MatchSessionState::Ended])->exists())->toBeFalse()
        ->and($live->currentDeployment()->static_server_id)->toBe(StaticServer::query()->where('name', ShowcaseGameCatalogue::LIVE_SERVER)->value('id'))
        ->and(Competition::query()->where('event_id', $next->getKey())->count())->toBe(4);
});
