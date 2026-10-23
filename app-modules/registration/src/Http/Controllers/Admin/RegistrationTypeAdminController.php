<?php

declare(strict_types=1);

namespace Konventix\Registration\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Brands\BrandUrl;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Models\Brand;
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
use Konventix\Registration\Enums\PriceDisplay;
use Konventix\Registration\Enums\RegistrationApproval;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Enums\RegistrationVisibility;
use Konventix\Registration\Enums\TaxClass;
use Konventix\Registration\Lookups\ConsoleEventSummaries;
use Konventix\Registration\Lookups\RegistrationTypeEditorOptions;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Queries\RegistrationTypeQuery;
use Konventix\Registration\Queries\RegistrationTypesAdminQuery;

/**
 * Operator console: the offer itself (ADR-0005, ADR-0029). Until this screen
 * existed, the central object of the whole product was created by seeder or
 * tinker.
 *
 * ADR-0015 (addendum §2.3): the list reads through
 * `RegistrationTypesAdminQuery`, the editor and the save find their type
 * through `RegistrationTypeQuery` (both `manage-registration-types`), the
 * writes are `CreateRegistrationType` / `UpdateRegistrationType` through the
 * dispatcher. The editor's option lists hang off the type row
 * (`Lookups\RegistrationTypeEditorOptions`); event pickers read
 * Registration's own event read model, never Event's table (ADR-0004).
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

    public function index(
        Request $request,
        BrandUrl $brandUrl,
        ConsoleScope $scope,
        ActionDispatcher $dispatcher,
        ConsoleEventSummaries $events,
    ): Response {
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

        $types = $dispatcher->query(
            RegistrationTypesAdminQuery::class,
            $brand === null ? $scope->brandIds() : [$brand],
            $event,
            $request->filled('search') ? $request->string('search')->trim()->toString() : null,
            $sort,
        )
            ->paginate($perPage)
            ->withQueryString();

        // Name and slug in one pass, for the events this page actually
        // shows. The slug is Registration's own projection of Event's
        // contract event (ADR-0004), and it is what "where a type is actually
        // offered" (A1) is built from — the event's public page on the
        // brand's own host, whose origin comes from `BrandUrl` because
        // `route()` on the admin host names the admin host (ADR-0029).
        /** @var list<string> $eventIds */
        $eventIds = array_values(array_unique(array_map(strval(...), $types->getCollection()->pluck('event_id')->all())));
        $summaries = $events->byEventIds($eventIds);

        // Only the brands whose types this page shows: the scope may hold many
        // more, and each is one more domain row read for nothing (#370).
        $pageBrandIds = $types->getCollection()->pluck('brand_id')->unique()->all();
        $brandBases = $brandUrl->basesFor(
            $scope->brands()->filter(fn (Brand $brand): bool => in_array((string) $brand->getKey(), $pageBrandIds, true)),
        );

        return Inertia::render('admin/registration-types/Index', [
            'types' => $types->through(fn (RegistrationType $type): array => [
                'id' => $type->getKey(),
                'name' => $type->name,
                'eventName' => $summaries->get($type->event_id)->name ?? $type->event_id,
                'eventPageUrl' => $this->eventPageUrl(
                    $brandBases[$type->brand_id] ?? null,
                    $summaries->get($type->event_id)->slug ?? null,
                ),
                'visibility' => $type->visibility->value,
                'approval' => $type->approval->value,
                'settlement' => $type->settlement->value,
                'confirmationGate' => $type->confirmation_gate->value,
                'price' => $type->price_declaration?->unitAmountNet,
                'registrations' => (int) $type->getAttribute('registrations_count'),
            ]),
            'brands' => $this->brandOptions(),
            'events' => $events->typeEditorOptions(),
            'options' => $this->axisOptions(),
            'filters' => $this->currentFilters($request, $sort, $perPage, ['brand' => $brand, 'event' => $event]),
        ]);
    }

    public function store(Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $brandId = $request->validate(['brand_id' => ['required', 'ulid', new VisibleBrand]])['brand_id'];

        /** @var RegistrationType $type */
        $type = $dispatcher->dispatch(CreateRegistrationType::class, $brandId, RegistrationTypeData::validateAndCreate($request->all()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Registration type created.')]);

        return to_route('admin.registration-types.edit', $type->getKey());
    }

    public function edit(
        string $registrationType,
        BrandUrl $brandUrl,
        ConsoleScope $scope,
        ActionDispatcher $dispatcher,
        ConsoleEventSummaries $events,
        RegistrationTypeEditorOptions $options,
    ): Response {
        $type = $this->type($dispatcher, $scope, $registrationType);

        $registrations = $options->registrationCount($type);
        $brand = $scope->brand($type->brand_id);
        $eventSlug = $events->slugOf($type->event_id);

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
            'events' => $events->typeEditorOptions($type->brand_id, include: $type->event_id),
            'quotas' => $options->quotas($type->brand_id),
            // ADR-0066 §9.1: the Entry conditions card.
            'entryConditions' => $options->entryConditions($type),
            // What the warning before saving is made of (spec §4.2).
            'entryConditionAssertions' => $options->assertionCounts($type),
            // D-REG-21: the sibling types this one may point at instead.
            'alternativeTypes' => $options->alternativeTypes($type),
            'options' => $this->axisOptions(),
            // ADR-0091 point 5: what the payment-method picker offers, with
            // whether the brand has connected each one.
            'paymentMethods' => $options->paymentMethods($type),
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

    public function update(Request $request, string $registrationType, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        $type = $this->type($dispatcher, $scope, $registrationType);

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

    /**
     * Through `RegistrationTypeQuery`: a reader without
     * `manage-registration-types` gets 403, an unknown or out-of-scope id 404.
     */
    private function type(ActionDispatcher $dispatcher, ConsoleScope $scope, string $id): RegistrationType
    {
        return $dispatcher->query(RegistrationTypeQuery::class, $scope->brandIds())->whereKey($id)->firstOrFail();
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
            // ADR-0091 point 2: the editor's settlement axis. "Paid" carries
            // the payment methods and is stored as `instant` or `invoice`
            // (`RegistrationTypeData::storedSettlement()`).
            'settlementAxis' => ['free', 'paid', 'external'],
            'confirmationGate' => array_column(ConfirmationGate::cases(), 'value'),
            'grantKind' => array_column(GrantKind::cases(), 'value'),
            'taxClass' => array_column(TaxClass::cases(), 'value'),
            'priceDisplay' => array_column(PriceDisplay::cases(), 'value'),
        ];
    }
}
