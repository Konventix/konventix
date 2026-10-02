<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Concerns;

use Illuminate\Http\Request;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelection;

/**
 * Shared server-side data-table query handling for operator-console index
 * endpoints (ADR-0029): `search`, `sort`, `dir`, `per_page` query params
 * plus declared filters, mirrored by the frontend `useDataTable` composable.
 *
 * Column allowlists stay per-controller — never sort on a column the
 * controller didn't explicitly allow.
 */
trait HasDataTableQuery
{
    /**
     * The sorts the last `resolveSort()` call allowed, echoed to the page by
     * `currentFilters()` so the table can warn about a sortable column the
     * controller would not honour (#403).
     *
     * @var array<int, string>
     */
    private array $dataTableSorts = [];

    /**
     * @param  array<int, string>  $allowedSorts
     * @return array{column: string, direction: 'asc'|'desc'}
     */
    protected function resolveSort(Request $request, array $allowedSorts, string $default): array
    {
        $this->dataTableSorts = $allowedSorts;

        $column = $request->string('sort')->toString();

        if (! in_array($column, $allowedSorts, true)) {
            $column = $default;
        }

        $direction = $request->string('dir')->toString() === 'desc' ? 'desc' : 'asc';

        return ['column' => $column, 'direction' => $direction];
    }

    protected function resolvePerPage(Request $request, int $default = 15, int $max = 100): int
    {
        $perPage = $request->integer('per_page', $default);

        return max(1, min($perPage, $max));
    }

    /**
     * Declared filters and their current values. A controller names each
     * filter it honours and, where the values are a closed set, the values
     * it accepts; anything else in the query string is dropped here rather
     * than reaching the query. The same declaration is what the toolbar
     * renders, so a filter exists in exactly one place.
     *
     * @param  array<string, list<string>|null>  $allowed  filter name => allowed values, or null for any non-empty string
     * @return array<string, string|null>
     */
    protected function resolveFilters(Request $request, array $allowed): array
    {
        $resolved = [];

        foreach ($allowed as $name => $values) {
            $value = $request->string($name)->toString();

            if ($value === '' || ($values !== null && ! in_array($value, $values, true))) {
                $resolved[$name] = null;

                continue;
            }

            $resolved[$name] = $value;
        }

        return $resolved;
    }

    /**
     * A filter whose default is the console selection (ADR-0029): absent
     * from the query string → the selection; the literal `all` → no filter,
     * because the user cleared it for this list; anything else → that value.
     *
     * The selection is a default, never a scope — "all brands" is a
     * legitimate view of an operator console, so a cleared filter has to
     * survive the next visit, which is why clearing sends `all` rather than
     * dropping the parameter.
     *
     * For a brand user the selected brand IS the scope (#163, design §4):
     * they always work inside the one brand they selected, so the `brand`
     * filter's request value — `all` or any brand id — is ignored. Every
     * other filter (the event, say) stays theirs to change or clear.
     */
    protected function resolveSelectionFilter(Request $request, string $name, ?string $selected): ?string
    {
        if ($name === 'brand' && ! app(ConsoleScope::class)->allBrandsAllowed()) {
            return $selected;
        }

        if (! $request->has($name)) {
            return $selected;
        }

        $value = $request->string($name)->toString();

        return ($value === '' || $value === 'all') ? null : $value;
    }

    /**
     * D-SEL-01: the brand filter of a brand-bound list — the selection unless
     * the list says otherwise (`all` or another brand).
     */
    protected function resolveBrandFilter(Request $request): ?string
    {
        return $this->resolveSelectionFilter($request, 'brand', app(ConsoleSelection::class)->brandId());
    }

    /**
     * The event filter of an event-bound list. It defaults from the selection
     * only while the brand filter still agrees with the selection — an event
     * of brand A is no default for a list showing brand B (the rule
     * RegistrationAdminController::declaredFilters() introduced).
     */
    protected function resolveEventFilter(Request $request, ?string $brand): ?string
    {
        $selection = app(ConsoleSelection::class);
        $default = ($brand === null || $brand === $selection->brandId()) ? $selection->eventId() : null;

        return $this->resolveSelectionFilter($request, 'event', $default);
    }

    /**
     * The brand filter's options, for a list whose brand filter defaults
     * from the console selection. Every such list offers the same set — the
     * brands the console scope lets this user see, by name (#163) — so it
     * is stated once here rather than copied into each controller.
     *
     * @return list<array{id: string, name: string}>
     */
    protected function brandOptions(): array
    {
        return app(ConsoleScope::class)->brandOptions();
    }

    /**
     * The query state the page echoes back to `useDataTable`: always
     * `search` (string|null), `sort` (string), `dir` (string) and
     * `per_page` (int), `sortable` (the allowed sorts), plus whatever `$extra` carries — normally the
     * `resolveFilters()` result, merged last. The declared shape stays
     * prose because `$extra` widens it per caller.
     *
     * @param  array{column: string, direction: 'asc'|'desc'}  $sort
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    protected function currentFilters(Request $request, array $sort, int $perPage, array $extra = []): array
    {
        return [
            'search' => $request->filled('search') ? $request->string('search')->toString() : null,
            'sort' => $sort['column'],
            'dir' => $sort['direction'],
            'per_page' => $perPage,
            'sortable' => $this->dataTableSorts,
            ...$extra,
        ];
    }
}
