<?php

declare(strict_types=1);

namespace Konventix\GameOps\Enums;

/**
 * Where a deployment's server came from (D-GOP-05, A5 #783): a Spawnpoint
 * lease, a catalogue server claimed for the match by the mode's provisioning,
 * or a server the desk attached (typed, or picked from the catalogue).
 *
 * The one fact generic code needs is `holdsLeases()`: whether the server is a
 * lease at a provider, which is read by status and given back by a call
 * (`ServerProvider`), or a server GameOps holds as a row only, whose release
 * is ending that row.
 */
enum DeploymentProvider: string
{
    case Spawnpoint = 'spawnpoint';
    case Manual = 'manual';
    case Catalogue = 'catalogue';

    /**
     * The stored values of every provider whose servers are leases: what the
     * reconcile's lease passes select on.
     *
     * @return list<string>
     */
    public static function leaseProviders(): array
    {
        return array_values(array_map(
            static fn (self $provider): string => $provider->value,
            array_filter(self::cases(), static fn (self $provider): bool => $provider->holdsLeases()),
        ));
    }

    public function holdsLeases(): bool
    {
        return match ($this) {
            self::Spawnpoint => true,
            self::Manual, self::Catalogue => false,
        };
    }
}
