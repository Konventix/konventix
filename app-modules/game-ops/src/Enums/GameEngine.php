<?php

declare(strict_types=1);

namespace Konventix\GameOps\Enums;

use Konventix\GameOps\Matches\EngineDefinition;
use Konventix\GameOps\Matches\Tmt2\Tmt2MatchHandler;

/**
 * The engine a game runs on (D-GOP-06). Typed rather than LanCore's
 * `metadata['engine']`, which named a column that did not exist and so never
 * matched. What an engine *is* lives in its definition (A1, #779): the only
 * place that knows the set of engines, so a new case without a definition
 * fails static analysis.
 *
 * `Manual` is the engine without server control (D-GOP-28, e.g. Minecraft
 * Varo): no match handler, no session, no TMT2. Its competitions run with
 * results entered by hand. The console calls it "Played by hand, no
 * server" (D-GOP-36); the stored value stays `manual`.
 */
enum GameEngine: string
{
    case Cs2 = 'cs2';
    case Manual = 'manual';

    /**
     * The engine's facts: handler, server kind, account provider, sides,
     * map rule and result unit. Exhaustive on purpose, no default arm.
     */
    public function definition(): EngineDefinition
    {
        return match ($this) {
            self::Cs2 => new EngineDefinition(
                handler: Tmt2MatchHandler::class,
                serverKind: ServerKind::Cs2,
                accountProvider: 'steam',
                sides: 2,
                mapRule: MapRule::PoolAtLeastBestOf,
                resultUnit: 'maps',
            ),
            self::Manual => EngineDefinition::none(),
        };
    }

    /**
     * Whether Konventix starts, configures and watches the game's matches on
     * a server. False means a match is played and its result entered by hand.
     */
    public function controlsServers(): bool
    {
        return $this->definition()->controlsServers();
    }

    /**
     * The engine as the console names it, in the reader's locale (D-GOP-36):
     * `manual` is easy to mix up with a manually attached server, so its
     * label says what it means.
     */
    public function label(): string
    {
        return match ($this) {
            self::Cs2 => 'CS2',
            self::Manual => __('Played by hand, no server'),
        };
    }
}
