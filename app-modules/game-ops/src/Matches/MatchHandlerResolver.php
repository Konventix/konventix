<?php

declare(strict_types=1);

namespace Konventix\GameOps\Matches;

use Illuminate\Contracts\Container\Container;
use Konventix\GameOps\Enums\GameEngine;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\MatchSession;

/**
 * Picks the handler for a game's engine (spec §5.2): a typed `engine` on the
 * game, never a metadata guess (the LanCore defect). The TMT2 handler joins
 * the map in slice 4. `using()` is the test seam.
 */
final class MatchHandlerResolver
{
    /**
     * @param  array<string, class-string<MatchHandler>>  $drivers  GameEngine value => handler
     */
    public function __construct(
        private readonly Container $container,
        private readonly array $drivers = [],
        private readonly ?MatchHandler $override = null,
    ) {}

    public static function using(MatchHandler $handler): self
    {
        return new self(app(), [], $handler);
    }

    /**
     * Null for an engine without server control (`manual`, D-GOP-28): there is
     * no automatic match, never an exception and never a fallback to TMT2.
     */
    public function for(GameEngine $engine): ?MatchHandler
    {
        if (! $engine->controlsServers()) {
            return null;
        }

        if ($this->override !== null) {
            return $this->override;
        }

        $driver = $this->drivers[$engine->value]
            ?? throw new HandlerRejected("No match handler is installed for the {$engine->value} engine.");

        /** @var MatchHandler */
        return $this->container->make($driver);
    }

    /**
     * The handler for the session's game, read without the brand scope.
     */
    public function forSession(MatchSession $session): ?MatchHandler
    {
        /** @var Game $game */
        $game = Game::withoutBrandScope()->findOrFail($session->game_id);

        return $this->for($game->engine);
    }
}
