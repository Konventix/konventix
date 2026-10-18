<?php

declare(strict_types=1);

namespace Konventix\Platform\Dashboard;

use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * A module's contribution to the dashboard's "needs attention" list (#503,
 * spec "Needs attention"): things somebody should act on now, each a count
 * with a link. Registered at boot through
 * `ModuleServiceProvider::registerAttentionProviders()`.
 *
 * `module()` names the module whose activation gates the provider; `query()`
 * the Query class `items()` reads through. The registry asks a provider only
 * when the module is on for a selected brand and the actor may run that
 * Query, and a provider that throws loses only its own items. `items()`
 * reads through `$dispatcher->as($actor)->query($this->query(), …)`,
 * narrowed to `$brandIds` (the dashboard's selected brands), and resolves
 * every request-bound binding at call time: the registry is a singleton.
 */
interface AttentionProvider
{
    public function module(): string;

    /**
     * @return class-string<Query<Model>>
     */
    public function query(): string;

    /**
     * @param  list<string>  $brandIds
     * @return list<AttentionItem>
     */
    public function items(Actor $actor, array $brandIds): array;
}
