<?php

declare(strict_types=1);

namespace Konventix\Platform\Reconciliation;

use Carbon\CarbonInterface;

/**
 * One module's side of the read-model reconciliation (#172, ADR-0004).
 *
 * Registration, Commerce and Admission duplicate facts by design and agree
 * eventually; the only way to compare them without one module reading
 * another's tables is for each module to answer questions about **its own**
 * tables, in scalars, and for Platform to put the answers side by side. A
 * source therefore offers two kinds of read, both named `<module>.<what>`:
 *
 * - a **scan**: keyset-paged rows of its own, `id`-ordered and capped, the
 *   shape that stays safe on a table of millions (no offset, no lock, one
 *   short statement per page);
 * - a **lookup**: facts about a batch of keys, for the other side of a check.
 *
 * Both are strictly reads. A source never writes, never takes a row lock and
 * never throws for an empty result; a brand-scoped run narrows by `$brandId`.
 * Rows are plain arrays of scalars so nothing model-shaped crosses a module
 * boundary.
 */
interface DriftSource
{
    public const string TAG = 'konventix.drift-sources';

    /**
     * @return list<string> every scan and lookup name this source answers
     */
    public function provides(): array;

    /**
     * Rows with `id > $after`, ordered by `id`, at most `$limit`. Only rows
     * that settled before `$settledBefore` (the in-flight grace: an event may
     * still be on its way to the other side).
     *
     * @return list<array<string, scalar|null>> each row carries `id` and `brand_id`
     */
    public function scan(string $scan, ?string $after, int $limit, CarbonInterface $settledBefore, ?string $brandId): array;

    /**
     * Facts about the given keys; a key with no fact is absent from the map.
     *
     * @param  list<string>  $keys
     * @return array<string, array<string, mixed>>
     */
    public function lookup(string $lookup, array $keys): array;
}
