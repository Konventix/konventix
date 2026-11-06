<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Konventix\Platform\Search\SearchResult;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One console search row as the palette and the results page render it (#677).
 * `badgeState` is `ok`, `warning`, `danger` or null (neutral).
 */
#[TypeScript]
final class SearchResultData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly string $typeLabel,
        public readonly string $title,
        public readonly ?string $subtitle,
        public readonly string $url,
        public readonly ?string $badge,
        public readonly ?string $badgeState,
        public readonly ?string $snippet,
        public readonly bool $personal,
        public readonly bool $exact,
    ) {}

    public static function ofResult(SearchResult $result): self
    {
        return new self(
            id: $result->id,
            type: $result->type,
            typeLabel: $result->typeLabel,
            title: $result->title,
            subtitle: $result->subtitle,
            url: $result->url,
            badge: $result->badge,
            badgeState: $result->badgeState,
            snippet: $result->snippet,
            personal: $result->personal,
            exact: $result->exact,
        );
    }
}
