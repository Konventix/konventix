<?php

declare(strict_types=1);

namespace Konventix\Platform\Search;

use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * A module's contribution to the console search (#677, ADR-0099): one
 * findable kind of thing (events, venues, accounts, orders …), read through
 * one Query. Registered at boot through
 * `ModuleServiceProvider::registerSearchSources()`, the way attention
 * providers are (`AttentionProvider`).
 *
 * `module()` names the module whose activation gates the source, per brand;
 * `type()` is the stable key of the kind of row it returns (the palette's
 * chips and the `types` filter use it); `query()` is the Query `results()`
 * reads through. The registry runs a source only when the actor may run that
 * Query (`canQuery`) and only for the brands where the module is on, and a
 * source that throws loses its own group, never the search.
 *
 * `results()` reads through `$dispatcher->as($actor)->query($this->query(), …)`
 * so the Query's own row narrowing applies (ADR-0015); it never reads a table
 * directly. It must stay inside `$request->brandIds`, take at most
 * `$request->limit` rows, escape the term with `LikeTerm` so `%` and `_` are
 * literal, and resolve every request-bound binding at call time: the registry
 * is a singleton.
 */
interface SearchSource
{
    public function module(): string;

    /** The stable key of the rows this source returns, e.g. `event`. */
    public function type(): string;

    /**
     * @return class-string<Query<*>>
     */
    public function query(): string;

    /**
     * @return list<SearchResult>
     */
    public function results(Actor $actor, SearchRequest $request): array;
}
