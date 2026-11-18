<?php

declare(strict_types=1);

namespace Konventix\Platform\Users;

use Konventix\Platform\Authorization\Actor;

/**
 * One line of the console's account page "What this person has done" (#800):
 * how many of a module's records belong to the account, read through that
 * module's own Query so the viewer's rights and brand reach apply (ADR-0015).
 * The module that owns the records provides the source; Identity's page asks
 * the registry and never reads another module's tables (ADR-0004).
 *
 * `module()` names the module whose activation gates the source per brand,
 * the way `SearchSource` does. `count()` returns how many records the account
 * has inside `$brandIds` (already narrowed to the brands the module is on
 * for), or null when the viewer may not run the module's Query: the line is
 * then left out, with no sign that one exists.
 */
interface AccountFootprintSource
{
    public function module(): string;

    /** Stable key of the kind of record, e.g. `orders`. */
    public function key(): string;

    /** The line's label, already translated. */
    public function label(): string;

    /**
     * @param  list<string>  $brandIds
     */
    public function count(Actor $actor, string $userId, array $brandIds): ?int;
}
