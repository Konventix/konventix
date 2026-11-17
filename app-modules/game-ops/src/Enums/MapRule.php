<?php

declare(strict_types=1);

namespace Konventix\GameOps\Enums;

/**
 * What an engine asks of a match's map pool (A1, #779). Only the rule lives
 * here: which maps are in the pool and the best-of stay the discipline's
 * sporting choice (D-GOP-08). The value is what the catalogue publishes, so
 * Competition can ask for a pool without knowing the engine.
 */
enum MapRule: string
{
    /** The engine plays no maps: any pool, or none, is fine. */
    case None = 'none';

    /** A veto needs a pool with at least as many maps as the best-of. */
    case PoolAtLeastBestOf = 'pool_at_least_best_of';

    /**
     * Why the pool cannot carry the match, or null. The texts are stored as
     * the session's failure detail and shown on the desk as they are.
     *
     * @param  list<string>  $mapPool
     */
    public function problem(array $mapPool, int $bestOf): ?string
    {
        return match ($this) {
            self::None => null,
            self::PoolAtLeastBestOf => match (true) {
                $mapPool === [] => 'The discipline has no map pool.',
                count($mapPool) < $bestOf => sprintf('The map pool has %d maps, fewer than best of %d needs.', count($mapPool), $bestOf),
                default => null,
            },
        };
    }
}
