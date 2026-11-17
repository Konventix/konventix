<?php

declare(strict_types=1);

namespace Konventix\GameOps\Matches;

use Illuminate\Contracts\Container\Container;
use Konventix\GameOps\Enums\ConnectionKind;
use Konventix\GameOps\Enums\GameEngine;
use Konventix\GameOps\Models\MatchSession;

/**
 * Picks the handler for a game's engine (spec §5.2) from the engine's
 * definition (A1, #779): a typed `engine` on the game, never a metadata
 * guess (the LanCore defect), and no driver map of its own, so an engine
 * cannot have a definition here and a different handler there. `using()` is
 * the test seam.
 */
final class MatchHandlerResolver
{
    public function __construct(
        private readonly Container $container,
        private readonly ?MatchHandler $override = null,
    ) {}

    public static function using(MatchHandler $handler): self
    {
        return new self(app(), $handler);
    }

    /**
     * Null for an engine without a handler (`manual`, D-GOP-28): there is no
     * automatic match, never an exception and never a fallback to TMT2. Not
     * even the test override turns such an engine into an automatic one.
     */
    public function for(GameEngine $engine): ?MatchHandler
    {
        $handler = $engine->definition()->handler;

        if ($handler === null) {
            return null;
        }

        if ($this->override !== null) {
            return $this->override;
        }

        return $this->container->make($handler);
    }

    /**
     * The handler whose connection is of this kind, or null when no engine
     * uses one (a provider's connection, say). The console's connection test
     * asks here instead of naming a handler (A4, #782).
     */
    public function forConnection(ConnectionKind $kind): ?MatchHandler
    {
        foreach (GameEngine::cases() as $engine) {
            $handler = $this->for($engine);

            if ($handler !== null && $handler->connectionKind() === $kind) {
                return $handler;
            }
        }

        return null;
    }

    /**
     * Every connection kind some engine's handler talks through.
     *
     * @return list<ConnectionKind>
     */
    public function connectionKinds(): array
    {
        $kinds = [];

        foreach (GameEngine::cases() as $engine) {
            $kind = $this->for($engine)?->connectionKind();

            if ($kind !== null && ! in_array($kind, $kinds, true)) {
                $kinds[] = $kind;
            }
        }

        return $kinds;
    }

    /**
     * The handler for the engine the session was set up for.
     */
    public function forSession(MatchSession $session): ?MatchHandler
    {
        return $this->for($this->engineOf($session));
    }

    /**
     * The engine a session's match runs on: the one pinned on the session
     * (A3, #781), never the game's current one, so an engine change on the
     * game cannot reroute a running match's webhooks, chat or abort to
     * another handler. The rules a stored session is checked against before
     * the handler is called come from the same engine (`ConfigureMatch`).
     */
    public function engineOf(MatchSession $session): GameEngine
    {
        return $session->engine;
    }
}
