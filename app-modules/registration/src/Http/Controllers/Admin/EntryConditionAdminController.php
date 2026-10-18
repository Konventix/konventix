<?php

declare(strict_types=1);

namespace Konventix\Registration\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Rules\VisibleBrand;
use Konventix\Registration\Actions\ArchiveEntryCondition;
use Konventix\Registration\Actions\CreateEntryCondition;
use Konventix\Registration\Actions\UpdateEntryCondition;
use Konventix\Registration\Data\EntryConditionData;
use Konventix\Registration\Enums\EntryConditionVerification;
use Konventix\Registration\Lookups\ConsoleEventSummaries;
use Konventix\Registration\Models\EntryCondition;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Queries\EntryConditionQuery;
use Konventix\Registration\Queries\EntryConditionsQuery;

/**
 * Operator console: what a reduced fare rests on (ADR-0066, spec §9.1).
 *
 * Behind `registration.manage-entry-conditions` (D-REG-24) — a product job
 * beside the registration types, and deliberately not part of
 * `registration.desk`: the desk judges a declaration, it does not write the
 * terms of the offer. ADR-0015 (addendum §2.3): the list reads through
 * `EntryConditionsQuery`, the editor and both writes find their condition
 * through `EntryConditionQuery`, the writes go through the dispatcher.
 *
 * There is no destroy: a condition is archived, never deleted (spec §4.2).
 * The editor says out loud that `operator_checked` is advisory and that a
 * blocking check is `approval: required` on the type (D-REG-22).
 */
#[ConsoleSelectionClass(SelectionClass::EventBound)]
class EntryConditionAdminController
{
    use HasDataTableQuery;

    public function index(Request $request, ConsoleScope $scope, ActionDispatcher $dispatcher, ConsoleEventSummaries $events): Response
    {
        $perPage = $this->resolvePerPage($request);
        $sort = $this->resolveSort($request, allowedSorts: ['name', 'key', 'verification', 'created_at'], default: 'name');

        $showArchived = $request->string('archived')->toString() === 'yes';

        // D-SEL-01: brand and event default from the console selection. A
        // condition without an event applies to every event of its brand, so
        // an event filter keeps those too.
        $brand = $this->resolveBrandFilter($request);
        $event = $this->resolveEventFilter($request, $brand);

        $conditions = $dispatcher->query(
            EntryConditionsQuery::class,
            $brand === null ? $scope->brandIds() : [$brand],
            $event,
            $request->filled('search') ? $request->string('search')->trim()->toString() : null,
            $showArchived,
        )
            ->orderBy($sort['column'], $sort['direction'])
            ->paginate($perPage)
            ->withQueryString();

        $brands = $scope->brandNames();

        return Inertia::render('admin/entry-conditions/Index', [
            'conditions' => $conditions->through(fn (EntryCondition $condition): array => [
                'id' => (string) $condition->getKey(),
                'brandName' => $brands[$condition->brand_id] ?? $condition->brand_id,
                'key' => $condition->key,
                'name' => $condition->name,
                'assertionText' => $condition->assertion_text,
                'verification' => $condition->verification->value,
                'archived' => $condition->isArchived(),
                'types' => (int) $condition->getAttribute('types_count'),
            ]),
            'brands' => $this->brandOptions(),
            'options' => $this->conditionOptions(),
            'events' => $events->filterOptions($brand),
            'filters' => $this->currentFilters($request, $sort, $perPage, [
                'brand' => $brand,
                'event' => $event,
                'archived' => $showArchived ? 'yes' : null,
            ]),
        ]);
    }

    public function store(Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $brandId = $request->validate(['brand_id' => ['required', 'ulid', new VisibleBrand]])['brand_id'];

        /** @var EntryCondition $condition */
        $condition = $dispatcher->dispatch(CreateEntryCondition::class, $brandId, EntryConditionData::validateAndCreate($request->all()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Entry condition created.')]);

        return to_route('admin.entry-conditions.edit', $condition->getKey());
    }

    public function edit(string $entryCondition, ConsoleScope $scope, ActionDispatcher $dispatcher, ConsoleEventSummaries $events): Response
    {
        $condition = $this->condition($dispatcher, $scope, $entryCondition);

        $brand = $scope->brand($condition->brand_id);

        return Inertia::render('admin/entry-conditions/Edit', [
            'condition' => [
                'id' => (string) $condition->getKey(),
                'brandName' => $brand->name ?? '—',
                'assertions' => (int) $condition->getAttribute('assertions_count'),
                ...EntryConditionData::fromModel($condition)->toArray(),
            ],
            'events' => $events->optionsOfBrand($condition->brand_id, include: $condition->event_id),
            'options' => $this->conditionOptions(),
            'types' => array_values($condition->registrationTypes->map(fn (RegistrationType $type): array => [
                'id' => (string) $type->getKey(),
                'name' => $type->name,
            ])->all()),
        ]);
    }

    public function update(Request $request, string $entryCondition, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        $condition = $this->condition($dispatcher, $scope, $entryCondition);

        $dispatcher->dispatch(UpdateEntryCondition::class, $condition, EntryConditionData::validateAndCreate($request->all()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Entry condition saved.')]);

        return to_route('admin.entry-conditions.edit', $condition->getKey());
    }

    /**
     * Archive, never delete (spec §4.2): the condition leaves the type
     * editor's picker and stays readable on every registration that ever
     * asserted it.
     */
    public function archive(string $entryCondition, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        $dispatcher->dispatch(ArchiveEntryCondition::class, $this->condition($dispatcher, $scope, $entryCondition));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Entry condition archived. Past declarations keep it.')]);

        return to_route('admin.entry-conditions.index');
    }

    /**
     * Through `EntryConditionQuery`: a reader without
     * `manage-entry-conditions` gets 403, an unknown or out-of-scope id 404.
     */
    private function condition(ActionDispatcher $dispatcher, ConsoleScope $scope, string $id): EntryCondition
    {
        return $dispatcher->query(EntryConditionQuery::class, $scope->brandIds())->whereKey($id)->firstOrFail();
    }

    /**
     * Every choice the editor may offer, from the enum itself — a fourth
     * verification kind would show up in the console without anybody editing
     * a page, and there is deliberately no fourth (D-REG-22).
     *
     * @return array<string, list<string>>
     */
    private function conditionOptions(): array
    {
        return [
            'verification' => array_column(EntryConditionVerification::cases(), 'value'),
        ];
    }
}
