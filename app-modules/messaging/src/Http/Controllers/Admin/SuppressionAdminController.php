<?php

declare(strict_types=1);

namespace Konventix\Messaging\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Messaging\Actions\LiftSuppression;
use Konventix\Messaging\Data\SuppressionRowData;
use Konventix\Messaging\Models\Suppression;
use Konventix\Messaging\Queries\MessageLogQuery;
use Konventix\Messaging\Queries\SuppressionsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * Settings › Sperrliste (#562 A8, §8.4). Reads through `SuppressionsQuery`
 * (403 without `messaging.manage-suppression-list`, rows of the console
 * scope only); "Sperre aufheben" re-finds the row through the same Query —
 * on the admin host route binding alone would read nothing (BrandScope) and
 * a sibling brand's id must answer 404 — then dispatches `LiftSuppression`,
 * whose row rule checks the brand again.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class SuppressionAdminController
{
    use HasDataTableQuery;

    /** `active` (default), `lifted`, `all`. */
    private const array STATES = ['active', 'lifted', 'all'];

    public function index(Request $request, ActionDispatcher $dispatcher, ConsoleSelection $selection, ConsoleScope $scope): Response
    {
        $rows = $dispatcher->query(SuppressionsQuery::class);

        $perPage = $this->resolvePerPage($request);
        $sort = $this->resolveSort($request, allowedSorts: ['suppressed_at', 'lifted_at', 'email'], default: 'suppressed_at');

        if (! $request->filled('sort')) {
            $sort['direction'] = 'desc';
        }

        $brandId = $this->resolveSelectionFilter($request, 'brand', $selection->brandId());
        $requested = $request->string('state')->toString();
        $state = in_array($requested, self::STATES, true) ? $requested : 'active';
        $brandNames = $scope->brandNames();
        $canOpenMessages = $dispatcher->canQuery(MessageLogQuery::class);

        $suppressions = $rows
            ->when($brandId !== null, fn ($query) => $query->where('messaging_suppressions.brand_id', $brandId))
            ->when($state === 'active', fn ($query) => $query->whereNull('messaging_suppressions.lifted_at'))
            ->when($state === 'lifted', fn ($query) => $query->whereNotNull('messaging_suppressions.lifted_at'))
            // % and _ are taken literally: a search for "a_b" finds that address only.
            ->when($request->filled('search'), fn ($query) => $query->where('messaging_suppressions.email', 'ilike', '%'.addcslashes($request->string('search')->trim()->toString(), '\\%_').'%'))
            ->orderBy('messaging_suppressions.'.$sort['column'], $sort['direction'])
            ->paginate($perPage)
            ->withQueryString();

        return Inertia::render('admin/suppressions/Index', [
            'suppressions' => $suppressions->through(fn (Suppression $suppression): array => SuppressionRowData::ofModel(
                $suppression,
                $brandNames[$suppression->brand_id] ?? '—',
                $canOpenMessages,
            )->toArray()),
            'brands' => $this->brandOptions(),
            'filters' => $this->currentFilters($request, $sort, $perPage, ['brand' => $brandId, 'state' => $state]),
        ]);
    }

    public function lift(string $suppression, ActionDispatcher $dispatcher): RedirectResponse
    {
        /** @var Suppression $row */
        $row = $dispatcher->query(SuppressionsQuery::class)->whereKey($suppression)->firstOrFail();

        $dispatcher->dispatch(LiftSuppression::class, $row);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Suppression lifted.')]);

        return back();
    }
}
