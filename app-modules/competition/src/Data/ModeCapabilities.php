<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What one mode of a catalogued game offers, as GameOps' engine definition
 * publishes it on `GameCatalogued` (A2, #780). Competition reads these
 * facts instead of the engine string (CONTRACT-01): a new engine needs no
 * Competition release. An unknown game or mode, and a projection written
 * before 0.45.0 that the catalogue backfill has not reached yet, offer
 * nothing (`none()`): the unsafe branch is never the default one.
 *
 * - `automated`: Konventix starts, configures and watches the match on a
 *   server; the only automation gate (D-GOP-30).
 * - `maps`: `none`, or `pool_at_least_best_of` (a veto needs a pool with
 *   at least as many maps as the best-of).
 * - `requiredAccount`: the account the engine places players by (`steam`),
 *   what the discipline's signup rule is prefilled from (D-GOP-31).
 */
#[TypeScript]
final class ModeCapabilities extends Data
{
    public const string MAPS_NONE = 'none';

    public const string MAPS_POOL_AT_LEAST_BEST_OF = 'pool_at_least_best_of';

    public function __construct(
        public readonly bool $automated,
        public readonly bool $reportsResults,
        public readonly string $maps,
        public readonly ?int $sides,
        public readonly ?string $requiredAccount,
        public readonly ?string $joinScheme,
    ) {}

    public static function none(): self
    {
        return new self(automated: false, reportsResults: false, maps: self::MAPS_NONE, sides: null, requiredAccount: null, joinScheme: null);
    }

    /**
     * From the mode's stored `capabilities`; anything missing or of the
     * wrong type reads as "offers nothing".
     */
    public static function ofProjected(mixed $capabilities): self
    {
        if (! is_array($capabilities)) {
            return self::none();
        }

        $maps = $capabilities['maps'] ?? null;
        $sides = $capabilities['sides'] ?? null;
        $account = $capabilities['requiredAccount'] ?? null;
        $join = $capabilities['joinScheme'] ?? null;

        return new self(
            automated: ($capabilities['automated'] ?? false) === true,
            reportsResults: ($capabilities['reportsResults'] ?? false) === true,
            maps: $maps === self::MAPS_POOL_AT_LEAST_BEST_OF ? self::MAPS_POOL_AT_LEAST_BEST_OF : self::MAPS_NONE,
            sides: is_int($sides) ? $sides : null,
            requiredAccount: is_string($account) && $account !== '' ? $account : null,
            joinScheme: is_string($join) && $join !== '' ? $join : null,
        );
    }

    /** Whether a mode of this kind needs a map pool for its veto. */
    public function needsMapPool(): bool
    {
        return $this->maps === self::MAPS_POOL_AT_LEAST_BEST_OF;
    }
}
