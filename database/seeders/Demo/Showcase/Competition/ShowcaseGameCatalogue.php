<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Competition;

use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Konventix\Competition\Actions\CreateDiscipline;
use Konventix\Competition\Data\DisciplineData;
use Konventix\Competition\Enums\DisciplineKind;
use Konventix\Competition\Enums\GameServerResultMode;
use Konventix\Competition\Models\Discipline;
use Konventix\GameOps\Actions\SaveGame;
use Konventix\GameOps\Actions\SaveStaticServer;
use Konventix\GameOps\Actions\ToggleStaticServer;
use Konventix\GameOps\Data\GameInput;
use Konventix\GameOps\Data\GameModeInput;
use Konventix\GameOps\Data\StaticServerInput;
use Konventix\GameOps\Enums\GameEngine;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\StaticServer;

/**
 * The brand-wide half of the showcase's tournaments (STORY.md "Brand-wide",
 * "GameOps"): the GameOps game catalogue, the static servers, and the three
 * disciplines every event's competitions are built on (interface table:
 * **Counter-Strike 2**, **Rocket League**, **Zeitrennen**).
 *
 * **No real game server is ever reachable.** GameOps' only automatic
 * provider is Spawnpoint and its only match handler TMT2; the demo brand
 * gets neither connection, so `game-ops:tick` can lease nothing and
 * `game-ops:reconcile` has nobody to probe (an absent connection fails a
 * request locally, before any network call). The static servers sit on
 * `.invalid` hosts (RFC 2606: never resolvable) with placeholder RCON
 * passwords, and the third one is switched off.
 *
 * **Rocket League has no GameOps game.** `GameEngine` knows only `cs2`, a
 * game needs an engine, and faking one would let the tick lease a CS2
 * server for a car-football match. Rocket League is a video-game discipline
 * without a game reference (a discipline may exist before its game does,
 * ADR-0062), so its matches never become sessions. The time trial is the
 * same: a discipline whose leaderboard needs no server at all.
 *
 * Idempotent: the game by slug, a server by name, a discipline by slug.
 * Writes as `game-ops:showcase-seed` and `competition:showcase-seed`.
 */
final class ShowcaseGameCatalogue
{
    public const string GAME_SLUG = 'cs2';

    public const string MODE_KEY = 'competitive-5on5';

    public const string CS2 = 'counter-strike-2';

    public const string ROCKET_LEAGUE = 'rocket-league';

    public const string TIME_TRIAL = 'zeitrennen';

    public const string MARIO_KART = 'mario-kart-8-deluxe';

    /** The CS2 map pool the veto runs over (Active Duty, autumn 2026). */
    public const array MAP_POOL = ['de_ancient', 'de_anubis', 'de_dust2', 'de_inferno', 'de_mirage', 'de_nuke', 'de_train'];

    /** The server the live session runs on. */
    public const string LIVE_SERVER = 'Demo-CS2 Server 1';

    /** The server the failed session was attached to. */
    public const string FAILED_SERVER = 'Demo-CS2 Server 2';

    /** Switched off: a reserve the desk cannot pick. */
    public const string RESERVE_SERVER = 'Demo-CS2 Server 3 (Reserve)';

    public function setUp(ShowcaseContext $context): void
    {
        $game = $this->game($context);
        $this->servers($context, $game);
        $this->disciplines($context, $game);
    }

    /**
     * Counter-Strike 2 with its one competitive mode (design §4.1). The lead
     * time is the console's default; nothing ever leases on it here.
     */
    private function game(ShowcaseContext $context): Game
    {
        $brandId = (string) $context->brand()->getKey();
        $existing = Game::query()->where('slug', self::GAME_SLUG)->first();

        if ($existing !== null) {
            return $existing;
        }

        /** @var Game */
        return $context->as('game-ops')->dispatch(SaveGame::class, $brandId, new GameInput(
            name: 'Counter-Strike 2',
            slug: self::GAME_SLUG,
            engine: GameEngine::Cs2,
            modes: [new GameModeInput(
                key: self::MODE_KEY,
                name: 'Competitive 5on5',
                teamSize: 5,
                spawnpointTemplate: 'cs2-competitive',
                ttlSeconds: 7200,
                leadMinutes: 10,
            )],
        ));
    }

    /**
     * Three hand-run servers in the catalogue (spec B12): two the desk can
     * pick, one switched off. Hosts under `.invalid`, so even a desk that
     * clicks "attach" reaches nothing.
     */
    private function servers(ShowcaseContext $context, Game $game): void
    {
        $brandId = (string) $context->brand()->getKey();

        foreach ([
            [self::LIVE_SERVER, 'cs2-1.demo.konventix.invalid', 27015, 27020, true, 'Reihe A, unter der Bühne.'],
            [self::FAILED_SERVER, 'cs2-2.demo.konventix.invalid', 27015, 27020, true, 'Reihe B, Technik-Rack.'],
            [self::RESERVE_SERVER, 'cs2-3.demo.konventix.invalid', 27015, null, false, 'Ersatzrechner, nur bei Ausfall einschalten.'],
        ] as [$name, $host, $port, $tvPort, $enabled, $notes]) {
            if (StaticServer::query()->where('name', $name)->exists()) {
                continue;
            }

            /** @var StaticServer $server */
            $server = $context->as('game-ops')->dispatch(SaveStaticServer::class, $brandId, new StaticServerInput(
                name: $name,
                host: $host,
                port: $port,
                gameId: (string) $game->getKey(),
                tvPort: $tvPort,
                rconPassword: 'showcase-rcon-placeholder',
                serverPassword: 'demo',
                notes: $notes,
            ));

            if (! $enabled) {
                $context->as('game-ops')->dispatch(ToggleStaticServer::class, $server, false);
            }
        }
    }

    /**
     * The four disciplines (ADR-0024, ADR-0062). CS2 carries the GameOps
     * game and mode, so a scheduled CS2 match becomes a session; its result
     * mode is the default, `automatic`. Nobody has to link Steam: the demo
     * accounts have no social identities.
     */
    private function disciplines(ShowcaseContext $context, Game $game): void
    {
        $brandId = (string) $context->brand()->getKey();

        foreach ([
            new DisciplineData(
                kind: DisciplineKind::VideoGame,
                name: 'Counter-Strike 2',
                slug: self::CS2,
                teamSize: 5,
                avgMatchMinutes: 60,
                allowDraws: false,
                gameId: (string) $game->getKey(),
                gameMode: self::MODE_KEY,
                mapPool: self::MAP_POOL,
                gameServerResults: GameServerResultMode::Automatic,
            ),
            new DisciplineData(
                kind: DisciplineKind::VideoGame,
                name: 'Rocket League',
                slug: self::ROCKET_LEAGUE,
                teamSize: 2,
                avgMatchMinutes: 15,
                allowDraws: false,
            ),
            new DisciplineData(
                kind: DisciplineKind::VideoGame,
                name: 'Zeitrennen',
                slug: self::TIME_TRIAL,
                teamSize: 1,
                avgMatchMinutes: 10,
                allowDraws: false,
            ),
            // Like Rocket League a video game without a GameOps game; its
            // grand prix are heats of a leaderboard, played on the consoles.
            new DisciplineData(
                kind: DisciplineKind::VideoGame,
                name: 'Mario Kart 8 Deluxe',
                slug: self::MARIO_KART,
                teamSize: 1,
                avgMatchMinutes: 20,
                allowDraws: false,
            ),
        ] as $data) {
            if (Discipline::query()->where('slug', $data->slug)->exists()) {
                continue;
            }

            $context->as('competition')->dispatch(CreateDiscipline::class, $brandId, $data);
        }
    }
}
