<?php

declare(strict_types=1);

namespace Konventix\GameOps\Enums;

/**
 * Where a game mode's servers come from (A5, #783, D-GOP-29, D-GOP-32): one
 * engine per game, provisioning per mode.
 *
 * - `none`: Konventix runs nothing for the mode. Its matches get no session,
 *   no server and no handler; they are played by hand.
 * - `spawnpoint`: a lease from the brand's Spawnpoint, taken a lead time
 *   before the match (D-GOP-05, D-GOP-09). Needs a template and a TTL.
 * - `catalogue`: a free server from the brand's own catalogue (#760) is
 *   claimed for the match and given back when it is over.
 *
 * `spawnpoint` is the stored value of every mode that had a template before
 * this setting existed, so those behave exactly as they did.
 */
enum Provisioning: string
{
    case None = 'none';
    case Spawnpoint = 'spawnpoint';
    case Catalogue = 'catalogue';

    /**
     * The provider a deployment of this mode is made by; null for a mode
     * that gets no server.
     */
    public function deploymentProvider(): ?DeploymentProvider
    {
        return match ($this) {
            self::None => null,
            self::Spawnpoint => DeploymentProvider::Spawnpoint,
            self::Catalogue => DeploymentProvider::Catalogue,
        };
    }

    /**
     * Whether Konventix provisions servers for the mode's matches: what the
     * catalogue publishes as `automated`, together with the engine.
     */
    public function provisions(): bool
    {
        return $this !== self::None;
    }

    /**
     * Whether the mode's settings name a Spawnpoint template, TTL and lead:
     * only a lease has those.
     */
    public function needsLease(): bool
    {
        return $this === self::Spawnpoint;
    }

    /**
     * The mode's setting as the console names it, in the reader's locale.
     */
    public function label(): string
    {
        return match ($this) {
            self::None => __('No server, played by hand'),
            self::Spawnpoint => __('Spawnpoint lease'),
            self::Catalogue => __('Free server from the catalogue'),
        };
    }
}
