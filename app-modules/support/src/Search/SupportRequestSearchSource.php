<?php

declare(strict_types=1);

namespace Konventix\Support\Search;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Search\LikeTerm;
use Konventix\Platform\Search\SearchRequest;
use Konventix\Platform\Search\SearchResult;
use Konventix\Platform\Search\SearchSource;
use Konventix\Support\Enums\SupportRequestState;
use Konventix\Support\Models\SupportRequest;
use Konventix\Support\Queries\SupportRequestsQuery;
use Konventix\Support\Scope\VisibleRequests;

/**
 * Support requests in the console search (#677, D-SRC-06): reference (the id),
 * message and external reference, read through the inbox's own
 * `SupportRequestsQuery`, so `VisibleRequests` decides what a person may see,
 * the "own brandless console reports" rule of a brand user included.
 *
 * **Not by address.** The reporter's address is not searchable, here as in the
 * inbox (`support/SPEC.md`: finding people by address is not triage, and
 * `support.view-reporter-contact` makes every such look-up a recorded one). A
 *
 * row shows the inbox's masked reporter (`j***@example.com`, "Account",
 * "Guest") to every reader, holders of the contact capability included: the
 * unmasked contact stays on the detail page, where each view is audited.
 *
 * **Snippet.** When the message is what matched, the row carries a short
 * excerpt around the hit. The reporter wrote it, so it may hold personal
 * details and is untrusted: it is cut at a fixed width, its whitespace and
 * control characters are flattened, and it is never interpreted (the palette
 * prints it as plain text). Only rows `VisibleRequests` lets the person read
 * reach this point, and every row is `personal`, so a search that returns one
 * is audited (D-SRC-07).
 *
 * **Scope.** `filed_on_brand_id` is provenance, not a `BelongsToBrand` scope,
 * and brandless console reports exist, so `SearchRequest::brandIds` does not
 * map one to one. When it is the person's whole reach, `VisibleRequests` is
 * the answer unchanged: an operator-level person finds the brandless reports
 * too. When the person narrowed the search to a picked brand, the inbox's brand
 * filter is repeated: that brand's reports, plus a brand user's own console
 * reports. `VisibleRequests` has no operator filter yet (#676), and this source
 * inherits that.
 */
final class SupportRequestSearchSource implements SearchSource
{
    /** Characters of the message kept on each side of the hit. */
    private const int SNIPPET_RADIUS = 60;

    public function module(): string
    {
        return 'support';
    }

    public function type(): string
    {
        return 'support-request';
    }

    public function query(): string
    {
        return SupportRequestsQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        $scope = app(ConsoleScope::class);
        $table = (new SupportRequest)->getTable();

        $requests = app(ActionDispatcher::class)->as($actor)->query(SupportRequestsQuery::class);

        if (array_diff($scope->brandIds(), $request->brandIds) !== []) {
            $requests->where(fn (Builder $brand) => $brand
                ->whereIn("{$table}.filed_on_brand_id", $request->brandIds)
                ->when(! $scope->allBrandsAllowed(), fn (Builder $own) => VisibleRequests::orOwnConsoleReport($own, $actor)));
        }

        // The columns the row prints; the context snapshot stays in the database.
        $rows = LikeTerm::containsOrKey($requests, $request->term, ["{$table}.id", "{$table}.message", "{$table}.external_reference"])
            ->select(["{$table}.id", "{$table}.filed_on_brand_id", "{$table}.user_id", "{$table}.email", "{$table}.categories", "{$table}.state", "{$table}.message", "{$table}.external_reference", "{$table}.created_at"])
            ->orderByDesc("{$table}.created_at")
            ->orderByDesc("{$table}.id")
            ->limit($request->limit)
            ->get();

        $brands = $scope->brandNames();
        $label = __('Support requests');
        $console = (string) __('Console');
        $term = Str::lower($request->term);

        $results = [];

        foreach ($rows as $row) {
            $categories = implode(', ', array_map(static fn ($category): string => $category->label(), $row->categoryCases()));
            $brand = $row->filed_on_brand_id === null ? $console : ($brands[$row->filed_on_brand_id] ?? null);

            $results[] = new SearchResult(
                id: (string) $row->getKey(),
                type: $this->type(),
                typeLabel: $label,
                title: $row->reference(),
                url: route('admin.support.requests.show', $row->getKey(), absolute: false),
                subtitle: implode(' · ', array_filter([$categories, $brand, $row->maskedReporter()], static fn (?string $part): bool => $part !== null && $part !== '')),
                badge: $row->state->label(),
                badgeState: match ($row->state) {
                    SupportRequestState::Received => SearchResult::STATE_WARNING,
                    SupportRequestState::Resolved => SearchResult::STATE_OK,
                    default => null,
                },
                snippet: $this->snippet($row->message, $request->term),
                personal: true,
                exact: Str::lower((string) $row->getKey()) === $term
                    || Str::lower($row->reference()) === $term
                    || ($row->external_reference !== null && Str::lower($row->external_reference) === $term),
            );
        }

        return $results;
    }

    /**
     * A flat excerpt of the message around the first hit, or null when the
     * term matched another column. Plain text only: whitespace and control
     * characters collapse to single spaces, so nothing the reporter typed can
     * shape the row.
     */
    private function snippet(string $message, string $term): ?string
    {
        $flat = trim((string) preg_replace('/[\s\p{C}]+/u', ' ', $message));
        $at = mb_stripos($flat, $term);

        if ($at === false) {
            return null;
        }

        $start = max(0, $at - self::SNIPPET_RADIUS);
        $length = mb_strlen($term) + 2 * self::SNIPPET_RADIUS;
        $excerpt = mb_substr($flat, $start, $length);

        return ($start > 0 ? '…' : '').$excerpt.($start + $length < mb_strlen($flat) ? '…' : '');
    }
}
