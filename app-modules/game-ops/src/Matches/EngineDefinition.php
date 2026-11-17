<?php

declare(strict_types=1);

namespace Konventix\GameOps\Matches;

use Konventix\GameOps\Enums\MapRule;
use Konventix\GameOps\Enums\ServerKind;
use Konventix\GameOps\Models\GameMode;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Sessions\SessionSnapshot;

/**
 * What an engine is, as facts in one place (A1, #779): which handler runs
 * its matches, what kind of server they need, which player account the
 * handler places players by, how many sides a match has, what it asks of
 * the map pool and what a reported score counts. `GameEngine::definition()`
 * holds one per engine behind an exhaustive `match`, so a new engine without
 * a definition fails static analysis, not a match at the event.
 *
 * Engines stay code, not admin data (review §3 "stays hard-coded"): a
 * handler is a class, and a data-driven engine would configure nothing real.
 * Steam stays the only account provider; the name is the provider key
 * Identity links accounts under.
 */
final readonly class EngineDefinition
{
    /**
     * @param  class-string<MatchHandler>|null  $handler  null: no match handler, the matches are played by hand
     * @param  int|null  $sides  the exact number of sides a match needs; null: no rule
     * @param  string|null  $resultUnit  what a reported score counts (`maps`); null: nothing is reported
     */
    public function __construct(
        public ?string $handler,
        public ?ServerKind $serverKind,
        public ?string $accountProvider,
        public ?int $sides,
        public MapRule $mapRule,
        public ?string $resultUnit,
    ) {}

    /**
     * An engine Konventix runs nothing for (`manual`, D-GOP-28): no handler,
     * no server kind, no account, no rules.
     */
    public static function none(): self
    {
        return new self(handler: null, serverKind: null, accountProvider: null, sides: null, mapRule: MapRule::None, resultUnit: null);
    }

    /**
     * Whether Konventix starts, configures and watches the matches on a
     * server. The session pipeline ends in the handler's `configure()`, so
     * it needs a handler; an engine with a server and no handler is not a
     * path yet (review A7).
     */
    public function controlsServers(): bool
    {
        return $this->handler !== null;
    }

    /**
     * Why an announced match can never be set up on this engine, or null.
     * Checked at announce time so the desk sees it hours ahead and no
     * server is leased for a match that cannot run. The sides first, then
     * the pool (#424).
     */
    public function problemsWith(SessionSnapshot $snapshot): ?string
    {
        return $this->problems($snapshot->sides, $snapshot->mapPool, $snapshot->bestOf);
    }

    /**
     * The same rules for a stored session: a re-announcement can change the
     * sides or shrink the pool while the server was provisioning, so
     * `ConfigureMatch` asks again before it calls the handler.
     */
    public function problemsWithSession(MatchSession $session): ?string
    {
        return $this->problems($session->sides, $session->map_pool, $session->best_of);
    }

    /**
     * What a mode of a game on this engine offers, as scalars for the
     * catalogue event (A2 publishes them; Competition reads them instead of
     * the engine string). Provisioning is a mode setting (A5, D-GOP-29,
     * D-GOP-32): a mode without it automates nothing, so it is not
     * `automated` and nothing reports its results, whatever the engine can
     * do. The other facts describe the game and stay the engine's.
     *
     * @return array{automated: bool, reportsResults: bool, maps: string, sides: int|null, requiredAccount: string|null, joinScheme: string|null}
     */
    public function capabilities(GameMode $mode): array
    {
        return [
            'automated' => $this->controlsServers() && $mode->provisioning->provisions(),
            'reportsResults' => $mode->provisioning->provisions() && $this->handler !== null && $this->resultUnit !== null,
            'maps' => $this->mapRule->value,
            'sides' => $this->sides,
            'requiredAccount' => $this->accountProvider,
            'joinScheme' => match ($this->serverKind) {
                ServerKind::Cs2 => 'steam_connect',
                ServerKind::MinecraftJava => 'address',
                null => null,
            },
        ];
    }

    /**
     * @param  array<array-key, mixed>  $sides
     * @param  list<string>  $mapPool
     */
    private function problems(array $sides, array $mapPool, int $bestOf): ?string
    {
        if ($this->sides !== null && count($sides) !== $this->sides) {
            return sprintf('A match needs exactly %s sides; this one has %d.', $this->sides === 2 ? 'two' : (string) $this->sides, count($sides));
        }

        return $this->mapRule->problem($mapPool, $bestOf);
    }
}
