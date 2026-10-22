<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Competition\Actions\AddStage;
use Konventix\Competition\Actions\CancelCompetition;
use Konventix\Competition\Actions\CloseSignup;
use Konventix\Competition\Actions\CreateCompetition;
use Konventix\Competition\Actions\FinishCompetition;
use Konventix\Competition\Actions\PublishCompetition;
use Konventix\Competition\Actions\ReopenSignup;
use Konventix\Competition\Actions\StartCompetition;
use Konventix\Competition\Actions\UnpublishCompetition;
use Konventix\Competition\Actions\UpdateCompetition;
use Konventix\Competition\Console\CompetitionEditorReader;
use Konventix\Competition\Console\CompetitionListReader;
use Konventix\Competition\Console\CompetitionTransitions;
use Konventix\Competition\Data\CompetitionData;
use Konventix\Competition\Data\PrizeRowData;
use Konventix\Competition\Data\PrizesPanelData;
use Konventix\Competition\Enums\CheckInMode;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\GameServerResultMode;
use Konventix\Competition\Enums\ProofPolicy;
use Konventix\Competition\Enums\ResultSubmissionMode;
use Konventix\Competition\Enums\StageEntrySource;
use Konventix\Competition\Enums\StageFormat;
use Konventix\Competition\Exceptions\IllegalCompetitionStateTransitionException;
use Konventix\Competition\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionPrize;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Queries\CompetitionPrizesQuery;
use Konventix\Competition\Queries\CompetitionsAdminQuery;
use Konventix\Competition\Queries\ConsoleCompetitionsQuery;
use Konventix\Competition\Queries\DisciplineChoicesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Operators\ConsoleEventSources;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Rules\VisibleBrand;
use Konventix\Platform\Slots\SlotRegistry;
use Konventix\Platform\Sponsors\SponsorDisplay;

/**
 * Operator console: competitions (design §9) and the lifecycle an organizer
 * drives them through (D-CMP-15, §4).
 *
 * ADR-0015 step 4 (R26, R27): the list, the editor and the finder of every
 * write read through `CompetitionsAdminQuery` (`view-competitions`), the
 * create page through `ConsoleCompetitionsQuery` (`manage-competitions`),
 * the form's disciplines through `DisciplineChoicesQuery`; the writes are
 * dispatched, and each Action carries `manage-competitions` and the console
 * row rule. The lifecycle moves through `/transition`, which dispatches the
 * one Action that owns the arrow; `CompetitionStatus::allowedTransitions()`
 * refuses anything else.
 *
 * Events come from Platform's `ConsoleEventSources` (Event registers the
 * only source); this module never reads Event's tables (ADR-0004). Another
 * operator's competition answers 404; a brand in scope with Competition off
 * the console's "module not enabled" page (`ScopesToOperator`).
 */
#[ConsoleSelectionClass(SelectionClass::EventBound)]
class CompetitionAdminController
{
    use HasDataTableQuery;
    use ScopesToOperator;

    public function index(Request $request, ConsoleSelection $selection, ConsoleEventSources $sources, ActionDispatcher $dispatcher, CompetitionListReader $reader): Response
    {
        $query = $dispatcher->query(
            CompetitionsAdminQuery::class,
            $this->operatorBrandIds(),
            $request->filled('search') ? $request->string('search')->trim()->toString() : null,
        );

        $perPage = $this->resolvePerPage($request);
        $sort = $this->resolveSort($request, allowedSorts: ['name', 'status', 'starts_at', 'created_at'], default: 'starts_at');
        $filters = [
            'brand' => $this->resolveSelectionFilter($request, 'brand', $selection->brandId()),
            'event' => $this->resolveSelectionFilter($request, 'event', $selection->eventId()),
            'status' => $this->resolveFilters($request, ['status' => array_column(CompetitionStatus::cases(), 'value')])['status'],
        ];

        $competitions = $query
            ->when($filters['brand'] !== null, fn ($builder) => $builder->where('brand_id', $filters['brand']))
            ->when($filters['event'] !== null, fn ($builder) => $builder->where('event_id', $filters['event']))
            ->when($filters['status'] !== null, fn ($builder) => $builder->where('status', $filters['status']))
            ->orderBy($sort['column'], $sort['direction'])
            ->orderBy('name')
            ->paginate($perPage)
            ->withQueryString();

        /** @var array<string, string> $eventNames */
        $eventNames = collect($sources->eventsFor($filters['brand']))->pluck('name', 'id')->all();

        return Inertia::render('admin/competitions/Index', [
            'competitions' => $reader->rows($competitions, $eventNames),
            'brands' => $this->operatorBrandOptions(),
            'events' => $this->operatorEvents($sources),
            'options' => $this->formOptions(),
            'canChatInbox' => $this->deskPowers($request)->opensChatInbox(),
            'filters' => $this->currentFilters($request, $sort, $perPage, $filters),
        ]);
    }

    public function create(ConsoleEventSources $sources, ConsoleSelection $selection, ActionDispatcher $dispatcher, CompetitionEditorReader $reader): Response
    {
        // The page's capability is `manage-competitions` (R26): asked here,
        // the builder never executed, so a viewer reads 403 and is logged.
        $dispatcher->query(ConsoleCompetitionsQuery::class, []);

        $events = $this->operatorEvents($sources);

        return Inertia::render('admin/competitions/Create', [
            'brands' => $this->operatorBrandOptions(),
            'events' => $events,
            // D-CMP-42: the form suggests the event's start as the signup close.
            'eventStarts' => $reader->eventStarts(array_column($events, 'id')),
            'disciplines' => $this->disciplineOptions($dispatcher),
            'options' => $this->formOptions(),
            'selection' => [
                'brandId' => $selection->brandId(),
                'eventId' => $selection->eventId(),
            ],
        ]);
    }

    public function store(Request $request, ConsoleEventSources $sources, ActionDispatcher $dispatcher): RedirectResponse
    {
        $brandId = $request->validate(['brand_id' => ['required', 'ulid', new VisibleBrand]])['brand_id'];
        $this->ensureOperatorOwns($brandId);

        $data = CompetitionData::validateAndCreate($request->all());

        $this->guardEvent($sources, $brandId, $data->eventId);

        $competition = $dispatcher->dispatch(CreateCompetition::class, $brandId, $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Competition created as a draft.')]);

        return to_route('admin.competitions.edit', $competition->getKey());
    }

    public function edit(string $competition, ConsoleEventSources $sources, SlotRegistry $slots, ActionDispatcher $dispatcher, SponsorDisplay $sponsors, MediaLibrary $library, CompetitionEditorReader $reader): Response
    {
        $model = $this->competitionRow($dispatcher, $competition);
        $stage = $reader->firstStage($model);

        $brand = app(ConsoleScope::class)->brand($model->brand_id);
        $events = $sources->eventsFor($model->brand_id);

        return Inertia::render('admin/competitions/Edit', [
            'competition' => [
                'id' => (string) $model->getKey(),
                'brandName' => $brand->name ?? '—',
                'status' => $model->status->value,
                'publishedAt' => $model->published_at?->toIso8601String(),
                'stageGenerated' => $stage?->isGenerated() ?? false,
                'entrants' => $reader->slotHolders($model),
                ...CompetitionData::ofCompetition($model, $stage)->toArray(),
            ],
            'events' => $events,
            // D-CMP-42: the form suggests the event's start as the signup close.
            'eventStarts' => $reader->eventStarts(array_column($events, 'id')),
            'disciplines' => $this->disciplineOptions($dispatcher, $model->brand_id),
            'options' => $this->formOptions(),
            'transitions' => CompetitionTransitions::options($model->status),
            'stages' => $reader->stages($model),
            'stageOptions' => [
                'format' => StageFormat::values(),
                'entrySource' => StageEntrySource::values(),
            ],
            // The stage panel's writable UI follows the Action that adds a
            // stage (R3: its subject is this competition).
            'canManage' => $dispatcher->can(AddStage::class, $model),
            // The Prizes section (competition sponsors and prizes design §4).
            'prizes' => (new PrizesPanelData(
                brandId: $model->brand_id,
                prizes: array_values($dispatcher->query(CompetitionPrizesQuery::class, $model)
                    ->get()
                    ->map(fn (CompetitionPrize $prize): PrizeRowData => PrizeRowData::ofPrize($prize))
                    ->all()),
                sponsors: $sponsors->choices($model->brand_id),
                media: $library->pickableImages($model->brand_id),
            ))->toArray(),
            // Other modules' contributions to the editor's header, resolved
            // with the competition's brand set (the slot registry gates on
            // the ambient brand and the admin host resolves none).
            'slots' => $brand === null ? [] : app(BrandContext::class)->withBrand(
                $brand,
                fn (): array => $slots->for('competition.admin.edit', [
                    'competitionId' => (string) $model->getKey(),
                    'brandId' => $model->brand_id,
                ])->map(fn (array $entry): array => [
                    'module' => $entry['module'],
                    'component' => $entry['component'],
                    'props' => $entry['props'],
                ])->all(),
            ),
        ]);
    }

    public function update(Request $request, string $competition, ConsoleEventSources $sources, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->competitionRow($dispatcher, $competition);
        $data = CompetitionData::validateAndCreate($request->all());

        $this->guardEvent($sources, $model->brand_id, $data->eventId);

        $dispatcher->dispatch(UpdateCompetition::class, $model, $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Competition saved.')]);

        return to_route('admin.competitions.edit', $model->getKey());
    }

    /**
     * One endpoint for the whole lifecycle (design §4). The body names the
     * state the organizer is moving to; this dispatches the Action that owns
     * that arrow and lets its own transition check refuse — as a field error,
     * because the button came from a page that has since gone stale.
     */
    public function transition(Request $request, string $competition, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->competitionRow($dispatcher, $competition);

        $target = CompetitionStatus::from($request->validate([
            'status' => ['required', 'string', 'in:'.implode(',', array_column(CompetitionStatus::cases(), 'value'))],
        ])['status']);

        try {
            $dispatcher->dispatch($this->transitionAction($model, $target), $model);
        } catch (IllegalCompetitionStateTransitionException $e) {
            throw ValidationException::withMessages(['status' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Competition is now :status.', [
            'status' => $target->label(),
        ])]);

        return back();
    }

    /**
     * The Action that owns the arrow. Two arrive at `Published`: the first
     * announcement and the reopen from `SignupClosed` (§4); they emit
     * different events, so where the competition stands decides.
     *
     * @return class-string
     */
    private function transitionAction(Competition $competition, CompetitionStatus $target): string
    {
        return match (true) {
            $target === CompetitionStatus::Published && $competition->status === CompetitionStatus::SignupClosed => ReopenSignup::class,
            $target === CompetitionStatus::Published => PublishCompetition::class,
            $target === CompetitionStatus::Draft => UnpublishCompetition::class,
            $target === CompetitionStatus::SignupClosed => CloseSignup::class,
            $target === CompetitionStatus::Running => StartCompetition::class,
            $target === CompetitionStatus::Finished => FinishCompetition::class,
            $target === CompetitionStatus::Cancelled => CancelCompetition::class,
        };
    }

    /**
     * The event has to be one the console knows for that brand: the same
     * source the picker was rendered from is the authority (ADR-0004).
     */
    private function guardEvent(ConsoleEventSources $sources, string $brandId, string $eventId): void
    {
        $known = collect($sources->eventsFor($brandId))->firstWhere('id', $eventId);

        if ($known === null || $known['brandId'] !== $brandId) {
            throw ValidationException::withMessages([
                'eventId' => __('That event is not one of this brand\'s.'),
            ]);
        }
    }

    /**
     * The disciplines the form may offer (`DisciplineChoicesQuery`), with
     * their brand so the create form can narrow them to the brand picked.
     *
     * @return list<array{id: string, name: string, brandId: string, teamSize: int, hasGame: bool, gameServerResults: string}>
     */
    private function disciplineOptions(ActionDispatcher $dispatcher, ?string $brandId = null): array
    {
        $brandIds = $brandId === null
            ? $this->operatorBrandIds()
            : array_values(array_intersect($this->operatorBrandIds(), [$brandId]));

        return array_values($dispatcher->query(DisciplineChoicesQuery::class, $brandIds)
            ->get()
            ->map(fn (Discipline $discipline): array => [
                'id' => (string) $discipline->getKey(),
                'name' => $discipline->name,
                'brandId' => $discipline->brand_id,
                'teamSize' => $discipline->team_size,
                'hasGame' => $discipline->game_id !== null,
                'gameServerResults' => $discipline->game_server_results->value,
            ])
            ->all());
    }

    /**
     * Every closed set the form offers, from the enums themselves.
     *
     * @return array<string, list<string>>
     */
    private function formOptions(): array
    {
        return [
            'status' => array_column(CompetitionStatus::cases(), 'value'),
            'stageFormat' => StageFormat::values(),
            'checkInMode' => array_column(CheckInMode::cases(), 'value'),
            'resultSubmissionMode' => array_column(ResultSubmissionMode::cases(), 'value'),
            'proofPolicy' => array_column(ProofPolicy::cases(), 'value'),
            'gameServerResults' => array_column(GameServerResultMode::cases(), 'value'),
        ];
    }
}
