<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Competition;

use Carbon\CarbonImmutable;
use Closure;
use Database\Seeders\Demo\Showcase\Persona;
use Database\Seeders\Demo\Showcase\ShowcaseClock;
use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcasePhase;
use Database\Seeders\Demo\Showcase\ShowcaseStage;
use Konventix\Competition\Actions\CreateTeam;
use Konventix\Competition\Actions\EnterCompetition;
use Konventix\Competition\Actions\ExpressInterest;
use Konventix\Competition\Actions\JoinTeamByCode;
use Konventix\Competition\Actions\WithdrawEntrant;
use Konventix\Competition\Enums\WithdrawalReason;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\Entrant;
use Konventix\Identity\Models\User;

/**
 * The entries phase of the tournaments: teams with their rosters, the
 * entries, the interested (STORY.md: "teams with members (multi-member, one
 * incomplete, join codes), David's team, pre-signup entries on Vorverkauf
 * (ticket-gated), interest").
 *
 * A team is founded by its captain (`CreateTeam`, which issues the invite
 * code), the others join with that code (`JoinTeamByCode`), and the captain
 * enters it (`EnterCompetition`) — the same three steps a player takes on
 * "Meine Turniere". Every person needs a ticket in their own name for the
 * event (D-CMP-40), so the players are the event's ticket holders
 * ({@see ShowcasePlayers}); an event without enough of them gets fewer
 * teams, and one without any gets none, said in a note.
 *
 * Personas: David captains **Team David** in the CS2 cup of the live edition
 * and of the presale; Ben captains **Bens Clan** there; Anna drives the live
 * time trial. Ben's clan is not the people of his row: their tickets are on
 * his order, and the Admission slice still hands them on (claim links, a
 * take-back), which a ticket locked by an entry would refuse.
 *
 * Under the event's clock: past events spread their entries over the
 * orchestrator's window, the live edition's are moved to the ten days
 * before it opened (its signup closed on the first afternoon), every other
 * event's are now.
 */
final class ShowcaseEntries
{
    public const string TEAM_DAVID = 'Team David';

    public const string BENS_CLAN = 'Bens Clan';

    /** @var list<string> */
    public const array CS2_TEAMS = ['Hafenkrähen', 'Kabelsalat', 'Nordlicht', 'Pixelpiraten', 'Rügen Rush', 'Sundschwimmer', 'Strelasund Sharks', 'Lötkolben', 'Ostseewellen'];

    /** @var list<string> */
    public const array ROCKET_LEAGUE_TEAMS = ['Turbo Möwen', 'Boost Bande', 'Fischbrötchen FC', 'Kreidefelsen', 'Leuchtturm', 'Backsteingotik', 'Hanse Hoppers', 'Seebrücke'];

    /** The presale team that stays one short of five (D-CMP-17). */
    public const string INCOMPLETE_TEAM = 'Hafenkrähen';

    /** The presale team whose captain withdrew it again. */
    public const string WITHDRAWN_TEAM = 'Nordlicht';

    /** @var array<string, string> user id => username, for solo team names */
    private array $usernames = [];

    private int $index = 0;

    private int $count = 1;

    private ?ShowcaseClock $clock = null;

    public function enter(ShowcaseEvent $event, ShowcaseContext $context): void
    {
        $players = ShowcasePlayers::at($event->event, $context);

        // The announced edition sells nothing yet; it says so itself below.
        if ($players->poolSize() === 0 && $event->stage !== ShowcaseStage::Announced) {
            if ($event->stage !== ShowcaseStage::Planning) {
                $context->note("competition: entries at {$event->event->slug} skipped, nobody holds a ticket in their own name (Ticketing/Admission)");
            }

            return;
        }

        $this->usernames = $this->usernames($context);
        $this->index = 0;
        $this->clock = $context->clock();

        match ($event->stage) {
            ShowcaseStage::Archived => $this->archived($event, $context, $players),
            ShowcaseStage::Concluded => $this->concluded($event, $context, $players),
            ShowcaseStage::Live => $this->live($event, $context, $players),
            ShowcaseStage::Presale => $this->presale($event, $context, $players),
            ShowcaseStage::Announced => $this->announced($event, $context, $players),
            ShowcaseStage::Cancelled => $this->cancelled($event, $context, $players),
            ShowcaseStage::Planning => null,
        };
    }

    private function archived(ShowcaseEvent $event, ShowcaseContext $context, ShowcasePlayers $players): void
    {
        $this->count = 4;
        $this->teams($event, $context, $players, ShowcaseCompetitions::ROCKET_LEAGUE_SLUG, array_slice(self::ROCKET_LEAGUE_TEAMS, 0, 4), 2);
    }

    private function concluded(ShowcaseEvent $event, ShowcaseContext $context, ShowcasePlayers $players): void
    {
        $this->count = 16;
        $this->teams($event, $context, $players, ShowcaseCompetitions::CS2_CUP_SLUG, array_slice(self::CS2_TEAMS, 0, 8), 5, powerOfTwo: true);
        $this->solos($event, $context, $players, ShowcaseCompetitions::TIME_TRIAL_SLUG, 8);
    }

    private function live(ShowcaseEvent $event, ShowcaseContext $context, ShowcasePlayers $players): void
    {
        $this->count = 50;

        $david = $players->persona(Persona::David);
        $ben = $players->persona(Persona::Ben);
        $named = [];

        if ($david !== null) {
            $named[self::TEAM_DAVID] = [$david];
        } else {
            $context->note('competition: Team David at the live edition skipped, David holds no ticket there');
        }

        if ($ben !== null) {
            $named[self::BENS_CLAN] = [$ben];
        }

        $this->teams($event, $context, $players, ShowcaseCompetitions::CS2_CUP_SLUG, self::CS2_TEAMS, 5, named: $named, limit: 8);
        $this->teams($event, $context, $players, ShowcaseCompetitions::ROCKET_LEAGUE_SLUG, self::ROCKET_LEAGUE_TEAMS, 2);

        $anna = $players->persona(Persona::Anna);
        $this->solos($event, $context, $players, ShowcaseCompetitions::TIME_TRIAL_SLUG, 10, $anna === null ? [] : [$anna]);
        $this->solos($event, $context, $players, ShowcaseCompetitions::MARIO_KART_SLUG, ShowcasePlay::MARIO_KART_FIELD);
    }

    /**
     * The main practice event (STORY.md "Demo-LAN Vorverkauf"): the CS2 cup
     * open for pre-signup with Team David, Bens Clan, two more complete
     * teams, one short of a player and one that withdrew again, plus people
     * looking for a team; Rocket League not open yet, collecting interest.
     */
    private function presale(ShowcaseEvent $event, ShowcaseContext $context, ShowcasePlayers $players): void
    {
        $this->count = 12;
        $cup = $this->competition($event, ShowcaseCompetitions::CS2_CUP_SLUG);

        if ($cup !== null) {
            $players->nextCompetition();
            $david = $players->persona(Persona::David);
            $ben = $players->persona(Persona::Ben);
            $rosters = [];

            if ($david !== null) {
                $players->reserve([$david]);
                $rosters[self::TEAM_DAVID] = [$david, ...$players->take(4)];
            } else {
                $context->note('competition: Team David at the presale skipped, David holds no ticket there');
            }

            if ($ben !== null) {
                $players->reserve([$ben]);
                $rosters[self::BENS_CLAN] = [$ben, ...$players->take(4)];
            }

            $rosters['Kabelsalat'] = $players->take(5);
            $rosters[self::INCOMPLETE_TEAM] = $players->take(3);
            $rosters[self::WITHDRAWN_TEAM] = $players->take(5);

            foreach ($rosters as $name => $roster) {
                if (count($roster) < ($name === self::INCOMPLETE_TEAM ? 3 : 5)) {
                    $context->note("competition: team {$name} at the presale skipped, not enough ticket holders");

                    continue;
                }

                $entrant = $this->enterTeam($event, $context, $cup, $name, $roster);

                if ($name === self::WITHDRAWN_TEAM) {
                    $this->at($event, fn () => $context->as('competition')->dispatch(WithdrawEntrant::class, $entrant, WithdrawalReason::CaptainWithdrew));
                }
            }

            $this->interest($event, $context, $cup, $players->take(3), [
                'Suche ein Team, spiele am liebsten Support.',
                'AWP oder Rifle, beides geht. Schreibt mich an!',
                'Noch ohne Team, komme mit zwei Freunden.',
            ]);
        }

        $rocketLeague = $this->competition($event, ShowcaseCompetitions::ROCKET_LEAGUE_SLUG);

        if ($rocketLeague !== null) {
            $players->nextCompetition();
            $this->interest($event, $context, $rocketLeague, $players->take(4), [
                'Suche Partnerin oder Partner für 2on2.',
                'Diamond-Rang, will einfach Spaß haben.',
                null,
                'Wer fährt mit mir?',
            ]);
        }
    }

    /**
     * The announced edition sells no tickets yet, so nobody passes the
     * ticket gate to say "interested" (D-CMP-40); this only finds someone
     * where tickets exist after all. Without them it stays quiet: the cup
     * is announced, its interest comes with the sale (STORY.md's "a
     * competition collecting interest" is the presale's Rocket League).
     */
    private function announced(ShowcaseEvent $event, ShowcaseContext $context, ShowcasePlayers $players): void
    {
        $cup = $this->competition($event, ShowcaseCompetitions::CS2_CUP_SLUG);

        if ($cup !== null && $players->poolSize() > 0) {
            $players->nextCompetition();
            $this->interest($event, $context, $cup, $players->take(3), ['Bin dabei, suche noch ein Team.', null, null]);
        }
    }

    private function cancelled(ShowcaseEvent $event, ShowcaseContext $context, ShowcasePlayers $players): void
    {
        $cup = $this->competition($event, ShowcaseCompetitions::CS2_CUP_SLUG);

        if ($cup === null) {
            return;
        }

        $this->count = 3;
        $players->nextCompetition();

        foreach ([['Strelasund Sharks', 5], ['Lötkolben', 5], ['Ostseewellen', 3]] as [$name, $size]) {
            $roster = $players->take($size);

            if (count($roster) < $size) {
                $context->note("competition: team {$name} at the Turniertag skipped, not enough ticket holders");

                continue;
            }

            $this->enterTeam($event, $context, $cup, $name, $roster);
        }
    }

    /**
     * Full teams from the pool, captain first; `$named` puts rosters started
     * by hand (a persona and their people) in front, filled up from the
     * pool. With `$powerOfTwo` the field is cut to 8 or 4 teams, so a past
     * single-elimination bracket has no byes.
     *
     * @param  list<string>  $names
     * @param  array<string, list<string>>  $named
     */
    private function teams(
        ShowcaseEvent $event,
        ShowcaseContext $context,
        ShowcasePlayers $players,
        string $slug,
        array $names,
        int $size,
        array $named = [],
        int $limit = PHP_INT_MAX,
        bool $powerOfTwo = false,
    ): void {
        $competition = $this->competition($event, $slug);

        if ($competition === null) {
            return;
        }

        $players->nextCompetition();
        $players->reserve(array_merge([], ...array_values($named)));

        $rosters = [];

        foreach ($named as $name => $start) {
            $rosters[$name] = [...$start, ...$players->take($size - count($start))];
        }

        foreach ($names as $name) {
            if (count($rosters) >= $limit) {
                break;
            }

            $rosters[$name] = $players->take($size);
        }

        $rosters = array_filter($rosters, fn (array $roster): bool => count($roster) === $size);

        if ($powerOfTwo) {
            $rosters = array_slice($rosters, 0, count($rosters) >= 8 ? 8 : (count($rosters) >= 4 ? 4 : 0), true);
        }

        if (count($rosters) < 2) {
            $context->note("competition: {$competition->name} at {$event->event->slug} has no field, not enough ticket holders");

            return;
        }

        foreach ($rosters as $name => $roster) {
            $this->enterTeam($event, $context, $competition, $name, $roster);
        }
    }

    /**
     * Solo entries for a leaderboard: a team of one, named after the
     * player's handle (a team's name is the captain's own, D-CMP-50).
     *
     * @param  list<string>  $first  placed before the pool
     */
    private function solos(ShowcaseEvent $event, ShowcaseContext $context, ShowcasePlayers $players, string $slug, int $count, array $first = []): void
    {
        $competition = $this->competition($event, $slug);

        if ($competition === null) {
            return;
        }

        $players->nextCompetition();
        $players->reserve($first);

        foreach ([...$first, ...$players->take($count - count($first))] as $userId) {
            $this->enterTeam($event, $context, $competition, $this->usernames[$userId] ?? $userId, [$userId]);
        }
    }

    /**
     * Founds the team as its captain, lets the others join with its code,
     * and enters it. A short roster enters `incomplete` (D-CMP-17).
     *
     * @param  list<string>  $roster  captain first
     */
    private function enterTeam(ShowcaseEvent $event, ShowcaseContext $context, Competition $competition, string $name, array $roster): Entrant
    {
        $brandId = (string) $context->brand()->getKey();
        $dispatcher = $context->as('competition');

        return $this->at($event, function () use ($dispatcher, $brandId, $competition, $name, $roster): Entrant {
            /** @var CompetitionTeam $team */
            $team = $dispatcher->dispatch(CreateTeam::class, $brandId, (string) $competition->event_id, $name, $roster[0]);

            foreach (array_slice($roster, 1) as $member) {
                $dispatcher->dispatch(JoinTeamByCode::class, $brandId, (string) $team->invite_code, $member);
            }

            /** @var Entrant */
            return $dispatcher->dispatch(EnterCompetition::class, $competition, $team->refresh(), []);
        });
    }

    /**
     * @param  list<string>  $userIds
     * @param  list<string|null>  $notes
     */
    private function interest(ShowcaseEvent $event, ShowcaseContext $context, Competition $competition, array $userIds, array $notes): void
    {
        if ($userIds === []) {
            $context->note("competition: interest in {$competition->name} at {$event->event->slug} skipped, nobody holds a ticket there yet");

            return;
        }

        foreach ($userIds as $position => $userId) {
            $this->at($event, fn () => $context->as('competition')->dispatch(ExpressInterest::class, $competition, $userId, $notes[$position] ?? null));
        }
    }

    private function competition(ShowcaseEvent $event, string $slug): ?Competition
    {
        return Competition::query()->where('event_id', $event->event->getKey())->where('slug', $slug)->first();
    }

    /**
     * Runs one write at its moment in the entries window, one after the
     * other, and returns what it returned.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $write
     * @return TReturn
     */
    private function at(ShowcaseEvent $event, Closure $write): mixed
    {
        $index = $this->index++;
        $count = max($this->count, $index + 1);

        $moment = match (true) {
            $event->isPast() => $event->spread(ShowcasePhase::Entries, $index, $count),
            $event->stage === ShowcaseStage::Live => $this->liveEntryMoment($event, $index, $count),
            default => null,
        };

        return $moment === null || $this->clock === null ? $write() : $this->clock->at($moment, $write);
    }

    /** Between ten days and two days before the live edition opened. */
    private function liveEntryMoment(ShowcaseEvent $event, int $index, int $count): CarbonImmutable
    {
        $from = $event->startsAt()->subDays(10);
        $span = 8 * 86400;

        return $from->addSeconds(intdiv($span * min($index, $count - 1), max(1, $count - 1)));
    }

    /**
     * @return array<string, string>
     */
    private function usernames(ShowcaseContext $context): array
    {
        $usernames = [];

        foreach ([...$context->members()->all(), ...array_map($context->persona(...), Persona::cases())] as $user) {
            /** @var User $user */
            $usernames[(string) $user->getKey()] = (string) $user->username;
        }

        return $usernames;
    }
}
