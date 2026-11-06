<?php

declare(strict_types=1);

namespace Konventix\Platform\Search;

use InvalidArgumentException;

/**
 * One row of the console search (#677, D-SRC-04): all the palette and the
 * results page know, so what produces it can be replaced. Scalars only
 * (ADR-0004).
 *
 * - `id`: the row's own key, stable across searches (the list key; the exact
 *   match test).
 * - `type` / `typeLabel`: the kind's stable key and its translated group name.
 * - `title`, `subtitle`: what the matching list shows for the row, nothing more
 *   (D-SRC-06).
 * - `url`: a path on the console host, only to a page the person can open.
 * - `badge` + `badgeState`: a short state word and its colour (`ok`, `warning`,
 *   `danger`; null is neutral).
 * - `snippet`: the matching passage of a long text; sources that match short
 *   fields leave it null. Full text (D-SRC-05) fills it in a later slice.
 * - `personal`: the row shows personal data about a person. Any such row in an
 *   answer makes the search auditable (D-SRC-07).
 * - `exact`: the term is this row's id or number, so it sits on top.
 */
final readonly class SearchResult
{
    public const string STATE_OK = 'ok';

    public const string STATE_WARNING = 'warning';

    public const string STATE_DANGER = 'danger';

    public function __construct(
        public string $id,
        public string $type,
        public string $typeLabel,
        public string $title,
        public string $url,
        public ?string $subtitle = null,
        public ?string $badge = null,
        public ?string $badgeState = null,
        public ?string $snippet = null,
        public bool $personal = false,
        public bool $exact = false,
    ) {
        if (! str_starts_with($url, '/') || str_starts_with($url, '//')) {
            throw new InvalidArgumentException("A search result links to a path on the console host, not {$url}.");
        }

        if ($badgeState !== null && ! in_array($badgeState, [self::STATE_OK, self::STATE_WARNING, self::STATE_DANGER], true)) {
            throw new InvalidArgumentException("Unknown search badge state {$badgeState}.");
        }
    }
}
