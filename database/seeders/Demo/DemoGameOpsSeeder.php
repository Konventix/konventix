<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use Konventix\GameOps\Actions\SaveConnection;
use Konventix\GameOps\Actions\SaveGame;
use Konventix\GameOps\Data\ConnectionInput;
use Konventix\GameOps\Data\GameInput;
use Konventix\GameOps\Data\GameModeInput;
use Konventix\GameOps\Enums\ConnectionKind;
use Konventix\GameOps\Enums\GameEngine;
use Konventix\GameOps\Models\Game;
use Konventix\Platform\Models\Brand;

/**
 * A brand's GameOps catalogue and connections (design §4, §11): Counter-Strike 2
 * with one competitive mode, plus a Spawnpoint and a TMT2 connection so the
 * games and connections consoles have rows to show.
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
    }
}
