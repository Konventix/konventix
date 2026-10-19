<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Competition\Actions\CreateDiscipline;
use Konventix\Competition\Actions\UpdateDiscipline;
use Konventix\Competition\Console\DisciplineConsoleReader;
use Konventix\Competition\Data\DisciplineData;
use Konventix\Competition\Data\DisciplineRowData;
use Konventix\Competition\Enums\DisciplineKind;
use Konventix\Competition\Enums\GameServerResultMode;
use Konventix\Competition\Enums\LinkedProvider;
use Konventix\Competition\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Queries\DisciplinesAdminQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Rules\VisibleBrand;

/**
 * Operator console: disciplines (design §9). What is being contested — a
 * video game, a pinball table, a quiz, a judged contest (ADR-0024) — and the
 * contest defaults every competition of that discipline inherits.
 *
 * ADR-0015 step 4 (R26, R27): the list and the finder read through
 * `DisciplinesAdminQuery` (`manage-disciplines`, console scope); the counts
 * and the game picker through `DisciplineConsoleReader`; the writes are
 * dispatched with the console row rule. Another operator's discipline
 * answers 404.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
class DisciplineAdminController
{
    use HasDataTableQuery;
    use ScopesToOperator;

    public function index(Request $request, ConsoleSelection $selection, ActionDispatcher $dispatcher, DisciplineConsoleReader $reader): Response
    {
        $brandIds = $this->operatorBrandIds();
        $query = $dispatcher->query(
            DisciplinesAdminQuery::class,
            $brandIds,
            $request->filled('search') ? $request->string('search')->trim()->toString() : null,
        );

        $perPage = $this->resolvePerPage($request);
        $sort = $this->resolveSort($request, allowedSorts: ['name', 'slug', 'team_size', 'created_at'], default: 'name');
        $filters = [
            'brand' => $this->resolveSelectionFilter($request, 'brand', $selection->brandId()),
            'kind' => $this->resolveFilters($request, ['kind' => array_column(DisciplineKind::cases(), 'value')])['kind'],
        ];

        $brandNames = array_intersect_key(app(ConsoleScope::class)->brandNames(), array_flip($brandIds));

        $disciplines = $query
            ->when($filters['brand'] !== null, fn ($builder) => $builder->where('brand_id', $filters['brand']))
            ->when($filters['kind'] !== null, fn ($builder) => $builder->where('kind', $filters['kind']))
            ->orderBy($sort['column'], $sort['direction'])
            ->orderBy('name')
            ->paginate($perPage)
            ->withQueryString();

        $competitionCounts = $reader->competitionCounts(array_values(array_map(strval(...), $disciplines->getCollection()->pluck('id')->all())));

        return Inertia::render('admin/disciplines/Index', [
            'disciplines' => $disciplines->through(fn (Discipline $discipline): array => (new DisciplineRowData(
                id: (string) $discipline->getKey(),
                name: $discipline->name,
                slug: $discipline->slug,
                kind: $discipline->kind,
                brandName: $brandNames[$discipline->brand_id] ?? $discipline->brand_id,
                teamSize: $discipline->team_size,
                avgMatchMinutes: $discipline->avg_match_minutes,
                allowDraws: $discipline->allow_draws,
                gameId: $discipline->game_id,
                competitions: $competitionCounts[$discipline->getKey()] ?? 0,
            ))->toArray()),
            'brands' => $this->operatorBrandOptions($brandIds),
            'options' => $this->kindOptions(),
            'filters' => $this->currentFilters($request, $sort, $perPage, $filters),
        ]);
    }

    public function store(Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $brandId = $request->validate(['brand_id' => ['required', 'ulid', new VisibleBrand]])['brand_id'];
        $this->ensureOperatorOwns($brandId);

        $discipline = $dispatcher->dispatch(CreateDiscipline::class, $brandId, DisciplineData::validateAndCreate($request->all()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Discipline created.')]);

        return to_route('admin.disciplines.edit', $discipline->getKey());
    }

    public function edit(string $discipline, ActionDispatcher $dispatcher, DisciplineConsoleReader $reader): Response
    {
        $model = $this->disciplineRow($dispatcher, $discipline);

        $brand = app(ConsoleScope::class)->brand($model->brand_id);

        return Inertia::render('admin/disciplines/Edit', [
            'discipline' => [
                'id' => (string) $model->getKey(),
                'brandName' => $brand->name ?? '—',
                ...DisciplineData::fromModel($model)->toArray(),
            ],
            'options' => $this->kindOptions(),
            'catalogue' => $reader->catalogue($model),
            'competitions' => $reader->competitionsUsing($model),
        ]);
    }

    public function update(Request $request, string $discipline, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->disciplineRow($dispatcher, $discipline);

        $dispatcher->dispatch(UpdateDiscipline::class, $model, DisciplineData::validateAndCreate($request->all()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Discipline saved.')]);

        return to_route('admin.disciplines.edit', $model->getKey());
    }

    /**
     * The form's closed sets: the kinds, the providers a discipline may
     * require everyone to have linked (design §5.6), and the game-server
     * result modes. The select adds "None" itself.
     *
     * @return array{kind: list<string>, linkedProvider: list<array{value: string, label: string}>, gameServerResults: list<string>}
     */
    private function kindOptions(): array
    {
        return [
            'kind' => array_column(DisciplineKind::cases(), 'value'),
            'linkedProvider' => array_map(
                static fn (LinkedProvider $provider): array => ['value' => $provider->value, 'label' => $provider->label()],
                LinkedProvider::cases(),
            ),
            'gameServerResults' => array_column(GameServerResultMode::cases(), 'value'),
        ];
    }
}
