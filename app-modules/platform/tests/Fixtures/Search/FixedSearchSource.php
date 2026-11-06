<?php

declare(strict_types=1);

namespace Konventix\Platform\Tests\Fixtures\Search;

use Closure;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Search\SearchRequest;
use Konventix\Platform\Search\SearchResult;
use Konventix\Platform\Search\SearchSource;
use Konventix\Platform\Tests\Fixtures\Dashboard\DiagnosticsFixtureQuery;

/**
 * A search source of the tests: whoever holds `platform.view-diagnostics` may run
 * its Query, and `$rows` decides what it returns for a request. `$requests`
 * records every request the registry handed it.
 */
final class FixedSearchSource implements SearchSource
{
    /** @var list<SearchRequest> */
    public array $requests = [];

    /**
     * @param  Closure(SearchRequest): list<SearchResult>|null  $rows
     */
    public function __construct(
        private readonly string $type = 'fixture',
        private readonly string $module = 'platform',
        private readonly ?Closure $rows = null,
    ) {}

    public function module(): string
    {
        return $this->module;
    }

    public function type(): string
    {
        return $this->type;
    }

    public function query(): string
    {
        return DiagnosticsFixtureQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        $this->requests[] = $request;

        return $this->rows === null
            ? [self::row($this->type, "{$this->type}-1", 'Fixture '.$request->term)]
            : ($this->rows)($request);
    }

    public static function row(string $type, string $id, string $title, bool $personal = false, bool $exact = false): SearchResult
    {
        return new SearchResult(
            id: $id,
            type: $type,
            typeLabel: ucfirst($type),
            title: $title,
            url: "/admin/fixture/{$id}",
            personal: $personal,
            exact: $exact,
        );
    }
}
