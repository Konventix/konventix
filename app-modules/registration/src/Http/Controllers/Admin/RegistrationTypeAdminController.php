<?php

declare(strict_types=1);

namespace Konventix\Registration\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Brands\BrandUrl;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Scopes\BrandScope;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Rules\VisibleBrand;
use Konventix\Platform\Slots\SlotRegistry;
use Konventix\Registration\Actions\CreateRegistrationType;
use Konventix\Registration\Actions\UpdateRegistrationType;
use Konventix\Registration\Data\RegistrationTypeData;
use Konventix\Registration\Enums\ConfirmationGate;
use Konventix\Registration\Enums\GrantKind;
use Konventix\Registration\Enums\Permission;
use Konventix\Registration\Enums\PriceDisplay;
use Konventix\Registration\Enums\RegistrationApproval;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Enums\RegistrationVisibility;
use Konventix\Registration\Enums\TaxClass;
use Konventix\Registration\Models\EntryCondition;
use Konventix\Registration\Models\EntryConditionAssertion;
use Konventix\Registration\Models\EventSummary;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;

/**
 * Operator console: the offer itself (ADR-0005, ADR-0029). Until this screen
 * existed, the central object of the whole product was created by seeder or
 * tinker.
 *
 * Types are brand-owned and this is the admin host, where `BrandScope`
 * hardens to zero rows (ADR-0029) — so every query escapes it deliberately,
 * relation loads included (.ai/rules).
 *
 * The event picker reads Registration's own event read model, never Event's
 * table (ADR-0004).
 *
 * The seating-fields slot (design §9.3) is resolved with the type's brand in
 * context, because `SlotRegistry` gates a gateable module on that brand's
 * activation and the admin host resolves none.
 */
#[ConsoleSelectionClass(SelectionClass::EventBound)]
class RegistrationTypeAdminController
{
    use HasDataTableQuery;

    public function __construct(private readonly SlotRegistry $slots) {}

    public function index(Request $request, BrandUrl $brandUrl, ConsoleScope $scope): Response
    {
        Gate::authorize(Permission::ManageRegistrationTypes->value);

        $perPage = $this->resolvePerPage($request);
        $sort = $this->resolveSort(
            $request,
            allowedSorts: ['event', 'name', 'settlement', 'approval', 'created_at'],
            default: 'event',
        );

        // The event sort defaults to newest first (#405); `resolveSort()`
        // only knows ascending unless `dir=desc` is sent.
        if ($sort['column'] === 'event' && ! $request->has('dir')) {
            $sort['direction'] = 'desc';
        }

        // D-SEL-01: brand and event default from the console selection, `all`
        // clears one, an explicit value wins.
        $brand = $this->resolveBrandFilter($request);
        $event = $this->resolveEventFilter($request, $brand);

        $types = RegistrationType::withoutBrandScope()
            ->when($request->filled('search'), function ($query) use ($request): void {
                $query->where('name', 'ilike', '%'.$request->string('search')->trim().'%');
            })
            ->when($brand !== null, fn ($query) => $query->forBrand($brand))
            ->when($event !== null, fn ($query) => $query->where('event_id', $event))
            ->when($sort['column'] === 'event', function ($query) use ($sort): void {
                $startsAt = fn () => EventSummary::withoutBrandScope()
                    ->whereColumn('event_id', 'registration_types.event_id')
                    ->limit(1);

                // Event-less types (summary not arrived) sort last in both
                // directions: a "has no start" key first, the start second.
                $query
                    ->orderBy($startsAt()->selectRaw('starts_at is null'))
                    ->orderBy($startsAt()->select('starts_at'), $sort['direction'])
                    ->orderBy('name');
            })
            ->when($sort['column'] !== 'event', fn ($query) => $query->orderBy($sort['column'], $sort['direction']))
            ->paginate($perPage)
            ->withQueryString();

        // Name and slug in one pass, for the events this page actually
        // shows: two `pluck()` sweeps over the whole projection read every
        // event of every brand twice, on a list that never shows more than
        // one page of types. The slug is Registration's own projection of
        // Event's contract event (ADR-0004), and it is what "where a type is
        // actually offered" (A1) is built from — the event's public page on
        // the brand's own host, whose origin comes from `BrandUrl` because
        // `route()` on the admin host names the admin host (ADR-0029).
        $events = EventSummary::withoutBrandScope()
            ->whereIn('event_id', $types->getCollection()->pluck('event_id')->unique()->all())
            ->get(['event_id', 'name', 'slug'])
            ->keyBy('event_id');

        // Only the brands whose types this page shows: the scope may hold many
        // more, and each is one more domain row read for nothing (#370).
        $pageBrandIds = $types->getCollection()->pluck('brand_id')->unique()->all();
        $brandBases = $brandUrl->basesFor(
            $scope->brands()->filter(fn (Brand $brand): bool => in_array((string) $brand->getKey(), $pageBrandIds, true)),
        );

        // withCount() re-applies BrandScope on the counted model, which reads
        // zero on this host — escape it per relation (.ai/rules).
        $registrationCounts = Registration::withoutBrandScope()
            ->selectRaw('registration_type_id, count(*) as aggregate')
            ->whereIn('registration_type_id', $types->getCollection()->pluck('id'))
            ->groupBy('registration_type_id')
            ->pluck('aggregate', 'registration_type_id');

        return Inertia::render('admin/registration-types/Index', [
            'types' => $types->through(fn (RegistrationType $type): array => [
                'id' => $type->getKey(),
                'name' => $type->name,
                'eventName' => $events[$type->event_id]->name ?? $type->event_id,
                'eventPageUrl' => $this->eventPageUrl(
                    $brandBases[$type->brand_id] ?? null,
                    $events[$type->event_id]->slug ?? null,
                ),
                'visibility' => $type->visibility->value,
                'approval' => $type->approval->value,
                'settlement' => $type->settlement->value,
                'confirmationGate' => $type->confirmation_gate->value,
                'price' => $type->price_declaration?->unitAmountNet,
                'registrations' => (int) ($registrationCounts[$type->getKey()] ?? 0),
            ]),
            'brands' => $this->brandOptions(),
            'events' => $this->eventOptions(),
            'options' => $this->axisOptions(),
            'filters' => $this->currentFilters($request, $sort, $perPage, ['brand' => $brand, 'event' => $event]),
        ]);
    }

    public function store(Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        Gate::authorize(Permission::ManageRegistrationTypes->value);

        $brandId = $request->validate(['brand_id' => ['required', 'ulid', new VisibleBrand]])['brand_id'];
        $type = $dispatcher->dispatch(CreateRegistrationType::class, $brandId, RegistrationTypeData::validateAndCreate($request->all()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Registration type created.')]);

        return to_route('admin.registration-types.edit', $type->getKey());
    }

    public function edit(string $registrationType, BrandUrl $brandUrl, ConsoleScope $scope): Response
    {
        Gate::authorize(Permission::ManageRegistrationTypes->value);

        $type = $this->find($registrationType);

        $registrations = Registration::withoutBrandScope()
            ->where('registration_type_id', $type->getKey())
            ->count();

        $brand = $scope->brand($type->brand_id);

        /** @var string|null $eventSlug */
        $eventSlug = EventSummary::withoutBrandScope()
            ->where('event_id', $type->event_id)
            ->value('slug');

        return Inertia::render('admin/registration-types/Edit', [
            'type' => [
                'id' => $type->getKey(),
                'brandName' => $brand->name ?? '—',
                ...RegistrationTypeData::fromModel($type)->toArray(),
            ],
            // The public page this type is offered on, on the brand's own
            // host — null while the event summary has not arrived or the
            // brand answers on no domain yet.
            'eventPageUrl' => $this->eventPageUrl(
                $brand === null ? null : $brandUrl->baseFor($brand),
                $eventSlug,
            ),
            'events' => $this->eventOptions($type->brand_id, include: $type->event_id),
            'quotas' => $this->quotaOptions($type->brand_id),
            // ADR-0066 §9.1: the Entry conditions card. The picker offers
            // the brand's live conditions plus any archived one this type
            // still holds — hiding the latter would let a save silently drop
            // a condition the type is still asking for.
            'entryConditions' => $this->entryConditionOptions($type),
            // What the warning before saving is made of (spec §4.2): how many
            // registrations a newly added condition leaves *not asserted*,
            // and how many historic assertions a removal leaves behind.
            'entryConditionAssertions' => $this->assertionCounts($type),
            // D-REG-21: the sibling types this one may point at instead.
            'alternativeTypes' => $this->alternativeTypeOptions($type),
            'options' => $this->axisOptions(),
            'registrations' => $registrations,
            // Terms freeze once anyone has registered under them — the form
            // disables what `UpdateRegistrationType` would refuse anyway.
            'termsFrozen' => $registrations > 0,
            // Design §9.3: a seating grant's fields come from Resources
            // through a slot, so this module never reads `resource_types`
            // (ADR-0004). The registry gates on the module's activation for
            // *a* brand, and the admin host has none in context — so the
            // slot is resolved with the type's brand set, which is also
            // what scopes the contribution's own query to that brand.
            'seatingSlots' => $brand === null ? [] : app(BrandContext::class)->withBrand(
                $brand,
                fn (): array => $this->slots
                    ->for('registration.type-editor.seating-fields', ['eventId' => $type->event_id])
                    ->map(fn (array $entry): array => [
                        'module' => $entry['module'],
                        'component' => $entry['component'],
                        'props' => $entry['props'],
                    ])
                    ->all(),
            ),
        ]);
    }

    public function update(Request $request, string $registrationType, ActionDispatcher $dispatcher): RedirectResponse
    {
        Gate::authorize(Permission::ManageRegistrationTypes->value);

        $type = $this->find($registrationType);

        $dispatcher->dispatch(UpdateRegistrationType::class, $type, RegistrationTypeData::validateAndCreate($request->all()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Registration type saved.')]);

        return to_route('admin.registration-types.edit', $type->getKey());
    }

    /**
     * The brand's own origin plus the event's public path — never the admin
     * host's, which is what `route()` would build here (ADR-0029). Null when
     * either half is missing, so the console names the page without linking
     * to one that would 404.
     */
    private function eventPageUrl(?string $base, ?string $slug): ?string
    {
        return $base === null || $slug === null ? null : $base.'/events/'.$slug;
    }

    private function find(string $registrationType): RegistrationType
    {
        /** @var RegistrationType */
        return RegistrationType::withoutBrandScope()
            ->with([
                'quotas' => fn ($query) => $query->withoutGlobalScope(BrandScope::class),
                // BrandScope re-applies on the *related* model in a relation
                // load and reads nothing on this host (.ai/rules) — the
                // escape is owed per relation, not once on the parent.
                'entryConditions' => fn ($query) => $query->withoutGlobalScope(BrandScope::class),
            ])
            ->findOrFail($registrationType);
    }

    /**
     * Archived events are not offered — but one already referenced by the
     * type stays in the list, or editing that type's name would silently
     * move it to another event.
     *
     * @return list<array{id: string, name: string, brandId: string}>
     */
    private function eventOptions(?string $brandId = null, ?string $include = null): array
    {
        return array_values(EventSummary::withoutBrandScope()
            ->when($brandId !== null, fn ($query) => $query->where('brand_id', $brandId))
            ->where(fn ($query) => $query->whereNull('archived_at')->orWhere('event_id', $include))
            ->orderBy('name')
            ->get()
            ->map(fn (EventSummary $summary): array => [
                'id' => $summary->event_id,
                'name' => $summary->name,
                'brandId' => $summary->brand_id,
            ])
            ->all());
    }

    /**
     * The conditions this type may demand: the brand's live catalogue, plus
     * any archived condition the type already holds (spec §4.2, the same
     * `include` rule the event picker follows).
     *
     * `assertionText` rides along because the card shows it inline — an
     * operator picking "Student ticket" is picking a sentence somebody will
     * be asked to tick, and a name alone hides exactly that.
     *
     * @return list<array{id: string, key: string, name: string, assertionText: string, verification: string, archived: bool}>
     */
    private function entryConditionOptions(RegistrationType $type): array
    {
        $held = $type->entryConditions->pluck('id')->all();

        return array_values(EntryCondition::withoutBrandScope()
            ->where('brand_id', $type->brand_id)
            ->where(fn ($query) => $query->whereNull('archived_at')->orWhereIn('id', $held))
            ->orderBy('name')
            ->get()
            ->map(fn (EntryCondition $condition): array => [
                'id' => (string) $condition->getKey(),
                'key' => $condition->key,
                'name' => $condition->name,
                'assertionText' => $condition->assertion_text,
                'verification' => $condition->verification->value,
                'archived' => $condition->isArchived(),
            ])
            ->all());
    }

    /**
     * How many assertions each of this type's registrations left behind, per
     * condition — the number the card names before a removal (spec §4.2).
     * Removing a condition keeps every one of them.
     *
     * @return array<string, int>
     */
    private function assertionCounts(RegistrationType $type): array
    {
        return EntryConditionAssertion::withoutBrandScope()
            ->whereIn('registration_id', Registration::withoutBrandScope()
                ->where('registration_type_id', $type->getKey())
                ->select('id'))
            ->selectRaw('entry_condition_id, count(*) as aggregate')
            ->groupBy('entry_condition_id')
            ->pluck('aggregate', 'entry_condition_id')
            ->map(fn ($count): int => (int) $count)
            ->all();
    }

    /**
     * The sibling types of the same event this one may offer instead
     * (D-REG-21) — never itself, and never across events: "buy the regular
     * ticket instead" has to lead somewhere the person can actually buy.
     *
     * @return list<array{id: string, name: string}>
     */
    private function alternativeTypeOptions(RegistrationType $type): array
    {
        return array_values(RegistrationType::withoutBrandScope()
            ->where('brand_id', $type->brand_id)
            ->where('event_id', $type->event_id)
            ->whereKeyNot($type->getKey())
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (RegistrationType $sibling): array => [
                'id' => (string) $sibling->getKey(),
                'name' => $sibling->name,
            ])
            ->all());
    }

    /**
     * @return list<array{id: string, name: string, capacity: int, consumed: int}>
     */
    private function quotaOptions(string $brandId): array
    {
        return array_values(Quota::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->orderBy('name')
            ->get()
            ->map(fn (Quota $quota): array => [
                'id' => (string) $quota->getKey(),
                'name' => $quota->name,
                'capacity' => $quota->capacity,
                'consumed' => $quota->consumed,
            ])
            ->all());
    }

    /**
     * Every axis value the form may offer, from the enums themselves — so a
     * new case shows up in the console without anyone editing a page.
     *
     * @return array<string, list<string>>
     */
    private function axisOptions(): array
    {
        return [
            'visibility' => array_column(RegistrationVisibility::cases(), 'value'),
            'approval' => array_column(RegistrationApproval::cases(), 'value'),
            'settlement' => array_column(RegistrationSettlement::cases(), 'value'),
            'confirmationGate' => array_column(ConfirmationGate::cases(), 'value'),
            'grantKind' => array_column(GrantKind::cases(), 'value'),
            'taxClass' => array_column(TaxClass::cases(), 'value'),
            'priceDisplay' => array_column(PriceDisplay::cases(), 'value'),
        ];
    }
}
