<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Data\ConsoleSearchData;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Search\ConsoleSearch;

/**
 * The console's search (#677, ADR-0099): the palette reads `results()` as JSON,
 * the "open as a page" view renders `index()`, and both run the same
 * `ConsoleSearch`, so they cannot drift apart. The page's URL carries the term as
 * list pages do (D-SRC-02, `useDataTable`), which puts it in the proxy's access
 * log like theirs; the palette fires on every pause while typing, so it POSTs
 * the term in the body and never in the URL. `http.request` logs no query string.
 *
 * The routes are throttled per person (`platform-search`, D-SRC-03) and their
 * answers are `no-store` (`NoStoreResponses`): they name people.
 *
 * The scope is the person's own reach (D-SRC-08); `scope` and `types` only
 * narrow it. A source whose capability the person lacks contributes no group.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
class ConsoleSearchController
{
    /** The page shows more per group than the palette, which expands a group on request. */
    private const int PAGE_LIMIT = 25;

    public function index(Request $request, ConsoleSearch $search): Response
    {
        $input = $this->input($request->query(), self::PAGE_LIMIT);
        $answer = $search->run($this->actor($request), $input['q'], $input['scope'], $input['types'], $input['limit']);

        return Inertia::render('admin/search/Index', [
            'search' => ConsoleSearchData::ofOutcome($answer['term'], $answer['scope'], $answer['outcome']),
            'types' => $input['types'],
        ]);
    }

    public function results(Request $request, ConsoleSearch $search): JsonResponse
    {
        // The body only: a `?q=` here would put the term back in the access log.
        $input = $this->input($request->post(), ConsoleSearch::DEFAULT_LIMIT);
        $answer = $search->run($this->actor($request), $input['q'], $input['scope'], $input['types'], $input['limit']);

        return response()->json(ConsoleSearchData::ofOutcome($answer['term'], $answer['scope'], $answer['outcome']));
    }

    /**
     * `?q[]=x` is a validation error, not a 500; a too long term is capped by
     * `LikeTerm::clean()`, not refused.
     *
     * @param  array<string, mixed>  $source  the query string of the page, the body of the palette's POST
     * @return array{q: string, scope: string, types: list<string>, limit: int}
     */
    private function input(array $source, int $defaultLimit): array
    {
        $validated = Validator::make($source, [
            'q' => ['nullable', 'string'],
            'scope' => ['nullable', 'in:'.implode(',', [ConsoleSearch::SCOPE_ALL, ConsoleSearch::SCOPE_BRAND, ConsoleSearch::SCOPE_EVENT])],
            'types' => ['nullable', 'array', 'max:20'],
            'types.*' => ['string', 'max:60'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.ConsoleSearch::MAX_LIMIT],
        ])->validate();

        /** @var list<string> $types */
        $types = array_values(array_unique($validated['types'] ?? []));

        return [
            'q' => (string) ($validated['q'] ?? ''),
            'scope' => (string) ($validated['scope'] ?? ConsoleSearch::SCOPE_ALL),
            'types' => $types,
            'limit' => (int) ($validated['limit'] ?? $defaultLimit),
        ];
    }

    private function actor(Request $request): Actor
    {
        $user = $request->user();

        abort_if($user === null, 403);

        return Actor::fromPrincipal($user);
    }
}
