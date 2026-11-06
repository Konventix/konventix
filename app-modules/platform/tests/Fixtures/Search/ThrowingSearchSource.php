<?php

declare(strict_types=1);

namespace Konventix\Platform\Tests\Fixtures\Search;

use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Search\SearchRequest;
use Konventix\Platform\Search\SearchSource;
use Konventix\Platform\Tests\Fixtures\Dashboard\DiagnosticsFixtureQuery;
use RuntimeException;

/** A source whose read breaks: the registry's failure guard must hold. */
final class ThrowingSearchSource implements SearchSource
{
    public function module(): string
    {
        return 'platform';
    }

    public function type(): string
    {
        return 'broken';
    }

    public function query(): string
    {
        return DiagnosticsFixtureQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        throw new RuntimeException('Search fixture failed.');
    }
}
