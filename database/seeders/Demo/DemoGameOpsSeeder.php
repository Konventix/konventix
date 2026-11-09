<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use Illuminate\Support\Str;
use Konventix\GameOps\Actions\SaveConnection;
use Konventix\GameOps\Actions\SaveGame;
use Konventix\GameOps\Actions\SaveStaticServer;
use Konventix\GameOps\Data\ConnectionInput;
use Konventix\GameOps\Data\GameInput;
use Konventix\GameOps\Data\GameModeInput;
use Konventix\GameOps\Data\StaticServerInput;
use Konventix\GameOps\Enums\ConnectionKind;
use Konventix\GameOps\Enums\FailureReason;
use Konventix\GameOps\Enums\GameEngine;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Enums\ServerKind;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\GameMode;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Models\StaticServer;
use Konventix\Platform\Models\Brand;

/**
 * A brand's GameOps catalogue and connections (design §4, §11): Counter-Strike 2
 * with one competitive mode, plus a Spawnpoint and a TMT2 connection so the
 * games and connections consoles have rows to show, and one session that
 * needs the desk (a player without a linked Steam account) so the sessions
 * console has a row and a page to show. The session is written the way a
 * seeder writes a read model: no Competition match stands behind it, and
 * nothing ever leases a server for it.
 *
 * Every connection value is an obvious placeholder on a reserved `.example`
 * or `.test` host — a demo never carries a real credential, and the seeded
 * connections are never tested or leased against.
 *
 * Only for an archetype that runs GameOps (the LAN); idempotent per brand.
 */
final class DemoGameOpsSeeder
{
    private const string SLUG = 'cs2';

    public function __construct(
        private readonly SaveGame $saveGame,
        private readonly SaveConnection $saveConnection,
        private readonly SaveStaticServer $saveStaticServer,
    ) {}

    public function handle(Brand $brand): void
    {
        $brandId = (string) $brand->getKey();

        if (! Game::withoutBrandScope()->forBrand($brandId)->where('slug', self::SLUG)->exists()) {
            $this->saveGame->handle($brandId, new GameInput(
                name: 'Counter-Strike 2',
                slug: self::SLUG,
                engine: GameEngine::Cs2,
                modes: [new GameModeInput(
                    key: 'competitive-5v5',
                    name: 'Competitive 5v5',
                    teamSize: 5,
                    spawnpointTemplate: 'cs2-competitive',
                    ttlSeconds: 7200,
                    leadMinutes: 10,
                )],
            ));
        }

        $this->saveConnection->handle($brandId, ConnectionKind::Spawnpoint, new ConnectionInput(
            baseUrl: 'https://spawnpoint.demo.example',
            tokenUrl: 'https://idp.demo.example/application/o/token/',
            clientId: 'demo-client-id',
            username: 'demo-user',
            password: 'demo-placeholder',
            webhookHmac: 'demo-placeholder',
        ));

        $this->saveConnection->handle($brandId, ConnectionKind::Tmt2, new ConnectionInput(
            baseUrl: 'https://tmt2.demo.example',
            token: 'demo-placeholder',
            webhookBaseUrl: 'https://konventix.demo.example',
        ));

        $this->seedSession($brandId);
        $this->seedServer($brandId);
        $this->seedMinecraftServer($brandId);
    }

    /**
     * One catalogue server so the servers console, and its history page, have
     * a row. An obvious placeholder on a reserved `.example` host; nothing is
     * ever leased from it or probed through it unless an event assigns it.
     */
    private function seedServer(string $brandId): void
    {
        if (StaticServer::withoutBrandScope()->forBrand($brandId)->exists()) {
            return;
        }

        $server = new StaticServer;
        $server->forceFill([
            'brand_id' => $brandId,
            'name' => 'Demo CS2 server',
            'host' => 'cs2.demo.example',
            'port' => 27015,
            'tv_port' => 27020,
            'is_enabled' => true,
        ])->save();
    }

    /**
     * One Minecraft entry for the servers console and its chat view (#760):
     * a placeholder `.example` host, never probed, no token generated.
     * Idempotent: a brand that has one keeps it.
     */
    private function seedMinecraftServer(string $brandId): void
    {
        if (StaticServer::withoutBrandScope()->forBrand($brandId)->where('kind', ServerKind::MinecraftJava)->exists()) {
            return;
        }

        $this->saveStaticServer->handle($brandId, new StaticServerInput(
            name: 'Minecraft Survival',
            host: 'minecraft.demo.example',
            port: ServerKind::MINECRAFT_DEFAULT_PORT,
            rconPassword: 'demo-placeholder',
            kind: ServerKind::MinecraftJava,
            rconPort: ServerKind::MINECRAFT_DEFAULT_RCON_PORT,
        ));
    }

    /**
     * One failed session for the sessions console: two demo teams, the
     * brand's Counter-Strike 2 mode, stuck on a missing Steam link.
     * Idempotent: a brand that has a session keeps it.
     */
    private function seedSession(string $brandId): void
    {
        if (MatchSession::withoutBrandScope()->forBrand($brandId)->exists()) {
            return;
        }

        $game = Game::withoutBrandScope()->forBrand($brandId)->where('slug', self::SLUG)->first();
        $mode = $game === null ? null : GameMode::withoutBrandScope()->forBrand($brandId)->where('game_id', $game->getKey())->first();

        if ($game === null || $mode === null) {
            return;
        }

        $session = new MatchSession;
        $session->forceFill([
            'brand_id' => $brandId,
            'competition_match_id' => (string) Str::ulid(),
            'competition_id' => (string) Str::ulid(),
            'event_id' => (string) Str::ulid(),
            'game_id' => $game->getKey(),
            'game_mode_id' => $mode->getKey(),
            'state' => MatchSessionState::Failed,
            'failure_reason' => FailureReason::MissingGameAccounts,
            'failure_detail' => 'Two players have no Steam account linked.',
            'failed_at' => now(),
            'scheduled_at' => now()->addHours(2),
            'best_of' => 1,
            'map_pool' => ['de_ancient', 'de_dust2', 'de_inferno', 'de_mirage', 'de_nuke'],
            'sides' => [
                ['entrant_id' => (string) Str::ulid(), 'name' => 'Team Rocket', 'member_user_ids' => [(string) Str::ulid(), (string) Str::ulid()]],
                ['entrant_id' => (string) Str::ulid(), 'name' => 'Team Aqua', 'member_user_ids' => [(string) Str::ulid(), (string) Str::ulid()]],
            ],
        ])->save();
    }
}
