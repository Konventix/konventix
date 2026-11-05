<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Competition;

use Carbon\CarbonImmutable;
use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcaseStage;
use Konventix\Competition\Actions\CreateCompetition;
use Konventix\Competition\Actions\PublishCompetition;
use Konventix\Competition\Actions\SaveCompetitionPrizes;
use Konventix\Competition\Data\CompetitionData;
use Konventix\Competition\Data\CompetitionPrizeInput;
use Konventix\Competition\Data\CompetitionPrizesInput;
use Konventix\Competition\Data\GrandPrixSettings;
use Konventix\Competition\Data\LeaderboardSettings;
use Konventix\Competition\Enums\CheckInMode;
use Konventix\Competition\Enums\GrandPrixLobbyDraw;
use Konventix\Competition\Enums\GrandPrixLobbyMode;
use Konventix\Competition\Enums\GrandPrixResultUnit;
use Konventix\Competition\Enums\LeaderboardAggregate;
use Konventix\Competition\Enums\LeaderboardDirection;
use Konventix\Competition\Enums\ProofPolicy;
use Konventix\Competition\Enums\ResultSubmissionMode;
use Konventix\Competition\Enums\StageFormat;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Discipline;

/**
 * The catalogue phase of the tournaments: which competitions each showcase
 * event offers (STORY.md per event, interface table: **CS2 5on5 Cup**,
 * **Rocket League 2on2**, **Zeitrennen**), created and published through
 * Competition's Actions with their prizes, and the event's and each
 * competition's sponsors.
 *
 * | Event       | CS2 5on5 Cup                    | Rocket League 2on2          | Zeitrennen            |
 * |-------------|---------------------------------|-----------------------------|-----------------------|
 * | Archiv      | –                               | single elimination, 4 teams | –                     |
 * | Rückblick   | single elimination, 8 teams     | –                           | leaderboard           |
 * | Live        | single elimination, desk check-in | group stage + playoffs    | leaderboard           |
 * | Vorverkauf  | signup open (ticket-gated)      | signup opens in two weeks   | draft                 |
 * | Ankündigung | signup opens eight weeks before | –                           | –                     |
 * | Turniertag  | signup open, called off later   | –                           | –                     |
 *
 * The live edition adds the **Mario Kart Grand-Prix-Meisterschaft** (#646):
 * a Grand Prix of 24 drivers in six lobbies over four cups, to test a
 * grand-prix tournament before one is planned for a real LAN.
 *
 * The signup closes at the event's start where the event is still ahead,
 * as the console form suggests; the live edition's closed on its first
 * afternoon. One prize per list names a sponsor (Hexatech).
 *
 * Runs under the event's clock. The live edition's catalogue is moved to a
 * month before its start (when it was published), so its history reads in
 * order; every other event's moment is the orchestrator's.
 */
final class ShowcaseCompetitions
{
    public const string CS2_CUP = 'CS2 5on5 Cup';

    public const string CS2_CUP_SLUG = 'cs2-5on5-cup';

    public const string ROCKET_LEAGUE = 'Rocket League 2on2';

    public const string ROCKET_LEAGUE_SLUG = 'rocket-league-2on2';

    public const string TIME_TRIAL = 'Zeitrennen';

    public const string TIME_TRIAL_SLUG = 'zeitrennen';

    public const string MARIO_KART = 'Mario Kart Grand-Prix-Meisterschaft';

    public const string MARIO_KART_SLUG = 'mario-kart-grand-prix';

    public function __construct(private readonly ShowcaseSponsors $sponsors) {}

    public function catalogue(ShowcaseEvent $event, ShowcaseContext $context): void
    {
        $seed = function () use ($event, $context): void {
            foreach ($this->plansFor($event) as $plan) {
                $this->create($event, $context, $plan);
            }

            $this->sponsors->selectForEvent($context, $event->event, $event->stage);
        };

        // The live edition runs on the real clock; its catalogue reads as if
        // it was set up when the event was published, a month before.
        if ($event->stage === ShowcaseStage::Live) {
            $context->clock()->at($event->startsAt()->subDays(30)->addHours(2), $seed);

            return;
        }

        $seed();
    }

    /**
     * @return list<ShowcaseCompetitionPlan>
     */
    private function plansFor(ShowcaseEvent $event): array
    {
        $now = CarbonImmutable::now();
        $start = $event->startsAt();

        return match ($event->stage) {
            ShowcaseStage::Archived => [
                $this->rocketLeague($now, $start, $start->addHours(3), StageFormat::SingleElimination, [], published: true, prizes: [
                    ['1. Platz', 'Wanderpokal „Demo-Möwe“', 'Der Pokal wandert zum nächsten Sieger.', null],
                ]),
            ],
            ShowcaseStage::Concluded => [
                $this->cs2($now, $start, $start->addHours(4), maxEntrants: 8),
                $this->timeTrial($now, $start->addHours(3), $start->addHours(4), published: true),
            ],
            ShowcaseStage::Live => [
                $this->cs2($now, $start->addHours(5), $start->addHours(8), maxEntrants: 8),
                $this->rocketLeague($now, $start->addHours(3), $start->addHours(4), StageFormat::GroupStage, ['group_size' => 4], published: true, prizes: [
                    ['1. Platz', '2 × Controller', null, null],
                    ['2. Platz', '2 × Kaffeebar-Flatrate', 'Für den Rest der LAN.', null],
                ]),
                $this->timeTrial($now, $start->addHours(2), $start->addHours(3), published: true),
                $this->marioKart($now, $start->addHours(2), $start->addHours(3)),
            ],
            ShowcaseStage::Presale => [
                $this->cs2($now, $start, $start->addHours(4), maxEntrants: 16),
                $this->rocketLeague($now->addDays(14), $start, $start->addHours(3), StageFormat::SingleElimination, [], published: true, prizes: [
                    ['1. Platz', '2 × Controller', null, null],
                ]),
                $this->timeTrial($start->subDays(7), $start->addHours(2), $start->addHours(3), published: false),
            ],
            ShowcaseStage::Announced => [
                $this->cs2($start->subWeeks(8), $start, $start->addHours(4), maxEntrants: 16),
            ],
            ShowcaseStage::Cancelled => [
                $this->cs2($now, $start, $start->addHours(2), maxEntrants: 8),
            ],
            ShowcaseStage::Planning => [],
        };
    }

    private function cs2(CarbonImmutable $opens, CarbonImmutable $closes, CarbonImmutable $starts, int $maxEntrants): ShowcaseCompetitionPlan
    {
        return new ShowcaseCompetitionPlan(
            name: self::CS2_CUP,
            slug: self::CS2_CUP_SLUG,
            discipline: ShowcaseGameCatalogue::CS2,
            stageName: 'Playoffs',
            format: StageFormat::SingleElimination->value,
            settings: ['best_of' => 1],
            checkInMode: CheckInMode::Desk,
            maxEntrants: $maxEntrants,
            signupOpensAt: $opens,
            signupClosesAt: $closes,
            startsAt: $starts,
            published: true,
            description: "Das Haupt-Turnier der Demo-LAN: Counter-Strike 2, fünf gegen fünf, K.-o.-System im Best of 1.\n\nMeldet euch als Team an. Wer noch keins hat, trägt sich als interessiert ein und findet hier Mitspielende.",
            rules: "- Anmeldung mit vollständigem Team (5 Spielende), jede Person braucht ein Ticket auf den eigenen Namen.\n- Check-in an der Turnierleitung eine Stunde vor dem Start.\n- Map-Veto vor jedem Spiel, Ergebnisse meldet die Kapitänin oder der Kapitän.\n- Bei Streit entscheidet die Turnierleitung.",
            prizes: [
                ['1. Platz', '5 × Gaming-Headset', 'Gestiftet von Hexatech.', ShowcaseSponsors::HEXATECH],
                ['2. Platz', '5 × Mauspad XL', null, null],
                ['3. Platz', 'Eine Runde Mate für das ganze Team', null, null],
            ],
            sponsors: [ShowcaseSponsors::HEXATECH, ShowcaseSponsors::BYTEFORGE],
        );
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  list<array{string, string, string|null, string|null}>  $prizes
     */
    private function rocketLeague(CarbonImmutable $opens, CarbonImmutable $closes, CarbonImmutable $starts, StageFormat $format, array $settings, bool $published, array $prizes): ShowcaseCompetitionPlan
    {
        return new ShowcaseCompetitionPlan(
            name: self::ROCKET_LEAGUE,
            slug: self::ROCKET_LEAGUE_SLUG,
            discipline: ShowcaseGameCatalogue::ROCKET_LEAGUE,
            stageName: $format === StageFormat::GroupStage ? 'Gruppenphase' : 'Playoffs',
            format: $format->value,
            settings: ['best_of' => 1, ...$settings],
            checkInMode: CheckInMode::None,
            maxEntrants: 8,
            signupOpensAt: $opens,
            signupClosesAt: $closes,
            startsAt: $starts,
            published: $published,
            description: 'Rocket League im Zweierteam: schnell, laut und ohne eigenen Server, gespielt wird an euren Plätzen.',
            rules: "- Zweierteams, jede Person mit Ticket auf den eigenen Namen.\n- Fünf Minuten pro Spiel, bei Gleichstand Verlängerung.\n- Beide Teams melden das Ergebnis.",
            prizes: $prizes,
        );
    }

    private function timeTrial(CarbonImmutable $opens, CarbonImmutable $closes, CarbonImmutable $starts, bool $published): ShowcaseCompetitionPlan
    {
        return new ShowcaseCompetitionPlan(
            name: self::TIME_TRIAL,
            slug: self::TIME_TRIAL_SLUG,
            discipline: ShowcaseGameCatalogue::TIME_TRIAL,
            stageName: 'Bestenliste',
            format: StageFormat::Leaderboard->value,
            settings: (new LeaderboardSettings(
                direction: LeaderboardDirection::Lower,
                aggregate: LeaderboardAggregate::Best,
                heats: null,
                unit: 's',
                decimals: 3,
            ))->toStageSettings(),
            checkInMode: CheckInMode::None,
            maxEntrants: 16,
            signupOpensAt: $opens,
            signupClosesAt: $closes,
            startsAt: $starts,
            published: $published,
            description: 'Eine Runde auf der Demo-Strecke, die schnellste Zeit zählt. Tragt eure Bestzeit selbst ein, die Turnierleitung bestätigt sie.',
            rules: "- Einzelwertung, beliebig viele Versuche.\n- Gewertet wird die beste bestätigte Zeit.\n- Ein Screenshot der Zeit hilft der Turnierleitung.",
            prizes: [['1. Platz', 'Ein Lenkrad für zu Hause', null, null]],
            sponsors: [ShowcaseSponsors::NORTHWIND],
        );
    }

    /**
     * The grand-prix championship (#646, #652): 24 drivers in six lobbies of
     * four drive four cups, each driver reporting the points of the game's
     * result screen; the best two of every lobby go on to an intermediate
     * round of three lobbies, whose winners and the best of the rest (one
     * fill-up) make a final of four. The qualifier names who advances; the
     * two later stages are added when the desk opens the competition
     * ({@see ShowcasePlay}), as a desk would.
     */
    private function marioKart(CarbonImmutable $opens, CarbonImmutable $closes, CarbonImmutable $starts): ShowcaseCompetitionPlan
    {
        return new ShowcaseCompetitionPlan(
            name: self::MARIO_KART,
            slug: self::MARIO_KART_SLUG,
            discipline: ShowcaseGameCatalogue::MARIO_KART,
            stageName: 'Vorrunde',
            format: StageFormat::GrandPrix->value,
            settings: self::marioKartRound(['races' => 4, 'advance_per_lobby' => 2]),
            checkInMode: CheckInMode::Desk,
            maxEntrants: 32,
            signupOpensAt: $opens,
            signupClosesAt: $closes,
            startsAt: $starts,
            published: true,
            description: "Vier Grand Prix, ein Pokal: Mario Kart 8 Deluxe im Grand-Prix-Stil.\n\nIn der Vorrunde fahrt ihr in sechs Lobbys zu je vier Fahrern vier Cups. Nach jedem Cup tragt ihr die Gesamtpunkte vom Ergebnisbildschirm des Spiels ein, höchstens 60 Punkte je Grand Prix; ein zweiter Fahrer der Lobby bestätigt. Die besten zwei jeder Lobby kommen in die Zwischenrunde (12 Fahrer, 3 Lobbys), dort die Lobbysieger plus der beste Zweite ins Finale mit vier Fahrern.",
            rules: "- Einzelwertung, die Punkte aller Cups einer Stufe werden addiert.\n- Bei Punktgleichheit entscheiden die meisten Cupsiege, dann die Platzierungen in den Cups, dann der letzte Cup. Ist danach noch nichts entschieden, entscheidet die Turnierleitung.\n- Eingetragen werden die Gesamtpunkte des Grand Prix, nicht die Platzierung.\n- Ein Foto vom Ergebnisbildschirm hilft der Turnierleitung bei Streitfällen.",
            prizes: [
                ['1. Platz', 'Goldener Pilz-Pokal', null, null],
                ['2. Platz', 'Zwei Wochen Kaffeebar-Flatrate', null, null],
            ],
            sponsors: [ShowcaseSponsors::NORTHWIND],
        );
    }

    /**
     * One stage of the championship: lobbies of four, fixed groups seeded as
     * a snake, a cup being the points of the result screen.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function marioKartRound(array $overrides = []): array
    {
        return array_merge(GrandPrixSettings::ofStageSettings([
            'lobby_size' => 4,
            'races' => 4,
            'result_unit' => GrandPrixResultUnit::CupPoints->value,
            'lobby_mode' => GrandPrixLobbyMode::Fixed->value,
            'lobby_draw' => GrandPrixLobbyDraw::Seeded->value,
        ])->toStageSettings(), $overrides);
    }

    private function create(ShowcaseEvent $event, ShowcaseContext $context, ShowcaseCompetitionPlan $plan): void
    {
        if (Competition::query()->where('event_id', $event->event->getKey())->where('slug', $plan->slug)->exists()) {
            return;
        }

        $disciplineId = Discipline::query()->where('slug', $plan->discipline)->value('id');

        if ($disciplineId === null) {
            $context->note("competition: {$plan->name} at {$event->event->slug} skipped, discipline {$plan->discipline} missing");

            return;
        }

        $brandId = (string) $context->brand()->getKey();
        $competition = $context->as('competition');

        /** @var Competition $created */
        $created = $competition->dispatch(CreateCompetition::class, $brandId, new CompetitionData(
            eventId: (string) $event->event->getKey(),
            disciplineId: (string) $disciplineId,
            name: $plan->name,
            slug: $plan->slug,
            stageName: $plan->stageName,
            stageFormat: $plan->format,
            checkInMode: $plan->checkInMode,
            checkInOpensMinutesBefore: 60,
            requiresEventCheckIn: false,
            resultSubmissionMode: ResultSubmissionMode::Participants,
            proofPolicy: ProofPolicy::Optional,
            description: $plan->description,
            rules: $plan->rules,
            maxEntrants: $plan->maxEntrants,
            signupOpensAt: $plan->signupOpensAt->toIso8601String(),
            signupClosesAt: $plan->signupClosesAt->toIso8601String(),
            startsAt: $plan->startsAt->toIso8601String(),
            stageSettings: $plan->settings,
        ));

        if ($plan->prizes !== []) {
            $competition->dispatch(SaveCompetitionPrizes::class, $created, new CompetitionPrizesInput(prizes: array_map(
                fn (array $prize): CompetitionPrizeInput => new CompetitionPrizeInput(
                    placement: $prize[0],
                    prize: $prize[1],
                    description: $prize[2],
                    sponsorId: $prize[3] === null ? null : $this->sponsors->id($prize[3]),
                ),
                $plan->prizes,
            )));
        }

        if ($plan->published) {
            $competition->dispatch(PublishCompetition::class, $created);
        }

        if ($plan->sponsors !== []) {
            $this->sponsors->selectForCompetition($context, (string) $created->getKey(), $plan->sponsors);
        }
    }
}
