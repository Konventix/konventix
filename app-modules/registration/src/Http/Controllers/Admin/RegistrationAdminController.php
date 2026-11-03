<?php

declare(strict_types=1);

namespace Konventix\Registration\Http\Controllers\Admin;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Exports\ExcelCsv;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Slots\SlotRegistry;
use Konventix\Registration\Actions\ApproveRegistration;
use Konventix\Registration\Actions\DecideEntryConditionAssertion;
use Konventix\Registration\Actions\ExportRegistrations;
use Konventix\Registration\Actions\ReduceRegistrationQuantity;
use Konventix\Registration\Data\DecideEntryConditionData;
use Konventix\Registration\Data\EntryConditionAssertionData;
use Konventix\Registration\Data\ReduceRegistrationQuantityData;
use Konventix\Registration\Enums\EntryConditionAssertionState;
use Konventix\Registration\Enums\EntryConditionReasonCode;
use Konventix\Registration\Enums\QuantityReductionReason;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Lookups\ConsoleEventSummaries;
use Konventix\Registration\Lookups\RegistrantDirectory;
use Konventix\Registration\Models\EntryCondition;
use Konventix\Registration\Models\Registrant;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationQuantityReduction;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Queries\RegistrationEntryConditionsQuery;
use Konventix\Registration\Queries\RegistrationExportQuery;
use Konventix\Registration\Queries\RegistrationsQuery;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Operator console: the organizer-side registration list (SPEC.md "The
 * approval workflow"; TODO.md "Organizer-side registration list with
 * filters, bulk approval, and export"). Registrant display data comes from
 * this module's own read model, never Identity's table (ADR-0004).
 *
 * ADR-0015 (addendum §2.3): every read goes through a Query —
 * `RegistrationsQuery` (list, detail row, and the finder of every write,
 * behaviour change §5 #3), `RegistrationExportQuery`,
 * `RegistrationEntryConditionsQuery` — and every write through the
 * dispatcher. The Queries escape `BrandScope` and narrow to the console
 * scope (ADR-0029, #163); a row outside it is a 404.
 */
#[ConsoleSelectionClass(SelectionClass::EventBound)]
class RegistrationAdminController
{
    use HasDataTableQuery;

    public function __construct(private readonly SlotRegistry $slots) {}

    public function index(
        Request $request,
        ActionDispatcher $dispatcher,
        ConsoleScope $scope,
        RegistrantDirectory $directory,
        ConsoleEventSummaries $events,
    ): Response {
        $perPage = $this->resolvePerPage($request);
        $sort = $this->resolveSort($request, allowedSorts: ['submitted_at', 'status', 'payment_status'], default: 'submitted_at');

        if (! $request->filled('sort')) {
            $sort['direction'] = 'desc';
        }

        $filters = $this->declaredFilters($request);

        $registrations = $dispatcher->query(RegistrationsQuery::class, $this->reach($scope, $filters['brand']), $filters, $this->search($request))
            ->orderBy($sort['column'], $sort['direction'])
            ->paginate($perPage)
            ->withQueryString();

        $registrants = $directory->byIds($this->registrantIds($registrations->getCollection()));

        // R3: the list has no single row the two Actions take, so the flags
        // read their declared capabilities. A reader without one never sees
        // the button, and the route authorizes again regardless.
        $viewer = Actor::fromPrincipal($request->user() ?? abort(401));

        return Inertia::render('admin/registrations/Index', [
            'registrations' => $registrations->through(function (Registration $registration) use ($registrants): array {
                /** @var Registrant|null $registrant */
                $registrant = $registrants->get($registration->registrant_user_id);

                return [
                    'id' => $registration->getKey(),
                    'eventId' => $registration->event_id,
                    'registrant' => $registrant === null ? $registration->registrant_user_id : $registrant->display_name,
                    'registrantEmail' => $registrant === null ? null : $registrant->email,
                    'organization' => $registration->organization_name,
                    'status' => $registration->status->value,
                    'paymentStatus' => $registration->payment_status->value,
                    // ISO 8601 with the offset, the same as this controller's
                    // own CSV export below: a system instant (ADR-0027) that
                    // the page shows in the reader's zone.
                    'submittedAt' => $registration->submitted_at->toIso8601String(),
                    'approvable' => $registration->status === RegistrationStatus::Submitted,
                    // D-REG-15: how many units the act buys, and whether any
                    // of them can be given back. `quantity > 1` is the whole
                    // rule — removing the last unit is a cancellation, which
                    // `CancelRegistration` owns.
                    'quantity' => $registration->quantity,
                    'reducible' => $registration->status === RegistrationStatus::Confirmed
                        && $registration->quantity > 1,
                ];
            }),
            'filters' => $this->currentFilters($request, $sort, $perPage, $filters),
            'statuses' => $this->statusValues(),
            'conditionStates' => $this->conditionFilterValues(),
            'brands' => $this->brandOptions(),
            'events' => $events->filterOptions($filters['brand']),
            'canReduceQuantity' => $viewer->can(ReduceRegistrationQuantity::capability()),
            'canVerifyEntryConditions' => $viewer->can(DecideEntryConditionAssertion::capability()),
            'reductionReasons' => array_map(
                fn (QuantityReductionReason $case): string => $case->value,
                QuantityReductionReason::cases(),
            ),
        ]);
    }

    /**
     * One registration, and the declarations it rests on (spec §9.1).
     *
     * The list is the union of three things, because D-REG-19 left the set
     * of conditions editable after a type has sold: what this registration
     * declared, what the type demands that it never declared (*not
     * asserted*, no row — the absence is the state), and what it declared
     * for a condition the type has since dropped (*no longer required*, the
     * row stays because it is evidence). `RegistrationEntryConditionsQuery`
     * hands every condition of the brand with the type's demand position and
     * this registration's assertion; declared ones come first, then the
     * demanded-but-undeclared ones.
     */
    public function show(
        string $registration,
        ActionDispatcher $dispatcher,
        ConsoleScope $scope,
        RegistrantDirectory $directory,
        ConsoleEventSummaries $events,
    ): Response {
        $model = $this->registration($dispatcher, $scope, $registration);

        $conditions = $dispatcher->query(RegistrationEntryConditionsQuery::class, $model)->get();
        $demanded = fn (EntryCondition $condition): bool => $condition->getAttribute('demand_position') !== null;

        $rows = $conditions
            ->filter(fn (EntryCondition $condition): bool => $condition->assertions->isNotEmpty())
            ->map(fn (EntryCondition $condition): EntryConditionAssertionData => EntryConditionAssertionData::ofAssertion(
                $condition->assertions->firstOrFail(),
                $condition,
                stillRequired: $demanded($condition),
            ))
            ->concat($conditions
                ->filter(fn (EntryCondition $condition): bool => $condition->assertions->isEmpty() && $demanded($condition))
                ->map(fn (EntryCondition $condition): EntryConditionAssertionData => EntryConditionAssertionData::ofUnasserted($condition)))
            ->values()
            ->all();

        /** @var Registrant|null $registrant */
        $registrant = $directory->byIds([$model->registrant_user_id])->get($model->registrant_user_id);
        $type = $model->getRelation('registrationType');

        return Inertia::render('admin/registrations/Show', [
            'registration' => [
                'id' => (string) $model->getKey(),
                'registrant' => $registrant->display_name ?? $model->registrant_user_id,
                'registrantEmail' => $registrant->email ?? null,
                'organization' => $model->organization_name,
                'typeName' => $type instanceof RegistrationType ? $type->name : $model->registration_type_id,
                'eventName' => $events->nameOf($model->event_id) ?? $model->event_id,
                'status' => $model->status->value,
                'paymentStatus' => $model->payment_status->value,
                'quantity' => $model->quantity,
                'submittedAt' => $model->submitted_at->toIso8601String(),
            ],
            'entryConditions' => $rows,
            // R3: the row is on the page, so the flag is the Action's own
            // check for it. The route authorizes again regardless.
            'canVerifyEntryConditions' => $dispatcher->can(DecideEntryConditionAssertion::class, $model),
            'reasonCodes' => array_map(
                fn (EntryConditionReasonCode $case): string => $case->value,
                EntryConditionReasonCode::cases(),
            ),
            // Other modules' cards on this page (#279: Resources' seats).
            // The console has no ambient brand, so the slots are resolved
            // with the registration's own — the module gate and the
            // contributions' queries need one.
            'slots' => $this->slotsFor($model),
        ]);
    }

    /**
     * @return array<int, array{module: string, component: string, props: array<string, mixed>}>
     */
    private function slotsFor(Registration $model): array
    {
        $brand = app(ConsoleScope::class)->brand((string) $model->brand_id);

        if ($brand === null) {
            return [];
        }

        return app(BrandContext::class)->withBrand(
            $brand,
            fn (): array => $this->slots
                ->for('registration.admin.show', [
                    'registrationId' => (string) $model->getKey(),
                    'brandId' => (string) $model->brand_id,
                    'eventId' => $model->event_id,
                ])
                ->map(fn (array $entry): array => [
                    'module' => $entry['module'],
                    'component' => $entry['component'],
                    'props' => $entry['props'],
                ])
                ->values()
                ->all(),
        );
    }

    /**
     * Verify, refuse or waive one declaration (spec §9.1, D-REG-22) through
     * `DecideEntryConditionAssertion` (`registration.verify-entry-conditions`).
     *
     * Advisory throughout: a refusal records a fact, and it neither cancels
     * the registration nor revokes an admission nor reaches Commerce (T-8,
     * ADR-0005). An operator who wants a blocking check sets
     * `approval: required` on the type.
     */
    public function decideEntryCondition(
        string $registration,
        string $entryCondition,
        DecideEntryConditionData $data,
        ActionDispatcher $dispatcher,
        ConsoleScope $scope,
        Request $request,
    ): RedirectResponse {
        $model = $this->registration($dispatcher, $scope, $registration);
        $condition = $dispatcher->query(RegistrationEntryConditionsQuery::class, $model)->whereKey($entryCondition)->firstOrFail();

        try {
            $dispatcher->dispatch(
                DecideEntryConditionAssertion::class,
                registration: $model,
                condition: $condition,
                state: $data->state,
                decidedByUserId: (string) $request->user()?->getKey(),
                reasonCode: $data->reasonCode,
            );
        } catch (ModelNotFoundException|AuthorizationDenied $e) {
            // 404 / 403, not a domain refusal (ADR-0015 step 2): `ModelNotFoundException`
            // is a `RuntimeException` too.
            throw $e;
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['state' => $e->getMessage()]);
        }

        // One sentence per outcome rather than the raw enum value in a
        // placeholder: `verified` is a wire value, not a word (ADR-0068).
        $message = match ($data->state) {
            EntryConditionAssertionState::Verified => __('Declaration recorded as verified.'),
            EntryConditionAssertionState::Refused => __('Declaration recorded as refused.'),
            EntryConditionAssertionState::Waived => __('Declaration recorded as waived.'),
            EntryConditionAssertionState::Asserted => __('Declaration recorded as declared.'),
        };

        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }

    /**
     * Partial cancellation (D-REG-15): `units` off a confirmed
     * registration's `quantity`, the quota units back, and — through
     * `RegistrationQuantityReduced` — the admissions revoked and the money
     * for exactly those units returned. The Action records the audit row
     * once the reduction has committed (R9).
     *
     * Every refusal — Admission's included, since its listener runs inside
     * the Action's transaction — arrives here as a `RuntimeException` and
     * becomes a validation message on the dialog. Nothing partial can
     * survive one: the transaction rolled back, so there is no reduction
     * row, no released quota, no queued refund and no audit row.
     */
    public function reduceQuantity(
        string $registration,
        ReduceRegistrationQuantityData $data,
        ActionDispatcher $dispatcher,
        ConsoleScope $scope,
        Request $request,
    ): RedirectResponse {
        $model = $this->registration($dispatcher, $scope, $registration);

        try {
            /** @var RegistrationQuantityReduction $reduction */
            $reduction = $dispatcher->dispatch(
                ReduceRegistrationQuantity::class,
                registration: $model,
                units: $data->units,
                reasonCode: $data->reasonCode->value,
                reasonNote: $data->reasonNote,
                reducedByUserId: (string) $request->user()?->getKey(),
            );
        } catch (ModelNotFoundException|AuthorizationDenied $e) {
            // 404 / 403, not a domain refusal (ADR-0015 step 2).
            throw $e;
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['units' => $e->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __(':units unit(s) removed; the money for them is on its way back.', [
                'units' => $reduction->units,
            ]),
        ]);

        return back();
    }

    /**
     * Bulk approval (TODO.md): each id runs through `ApproveRegistration`
     * individually — the Action owns the guards, so a mixed selection
     * approves what it legally can and reports the rest. The Query is asked
     * first, so a reader without `view-registrations` gets 403 before any
     * validation (as before); a reader with view but without approve gets a
     * hand-crafted invalid request's validation error before the approve
     * check (§5 #11); ids outside the console scope are skipped (as before);
     * a missing approve capability is a 403, never "skipped"; a row that
     * vanishes between the read and the Action is skipped.
     */
    public function bulkApprove(Request $request, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        $candidates = $dispatcher->query(RegistrationsQuery::class, $scope->brandIds());

        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['ulid'],
        ]);

        /** @var list<string> $ids */
        $ids = array_values($validated['ids']);

        $found = $candidates
            ->whereKey($ids)
            ->get()
            ->keyBy(fn (Registration $registration): string => (string) $registration->getKey());

        $approver = (string) $request->user()?->getKey();
        $approved = 0;
        $skipped = 0;

        foreach ($ids as $id) {
            $registration = $found->get($id);

            if ($registration === null) {
                $skipped++;

                continue;
            }

            try {
                $dispatcher->dispatch(ApproveRegistration::class, $registration, $approver);
                $approved++;
            } catch (AuthorizationDenied $e) {
                // 403 is an answer, never a skipped row (ADR-0015 step 2).
                throw $e;
            } catch (Throwable) {
                // Includes a `ModelNotFoundException`: a row the Action no
                // longer finds (deleted since the list was read) is skipped
                // like any other refusal, the rest of the selection runs on.
                $skipped++;
            }
        }

        Inertia::flash('toast', [
            'type' => $skipped === 0 ? 'success' : 'info',
            'message' => __(':approved approved, :skipped skipped.', ['approved' => $approved, 'skipped' => $skipped]),
        ]);

        return back();
    }

    /**
     * CSV export of the current filter set (TODO.md). `ExportRegistrations`
     * records the audit row first (R9), then the rows stream — an exhibitor
     * list is small, a visitor list may not be.
     */
    public function export(Request $request, ActionDispatcher $dispatcher, ConsoleScope $scope, RegistrantDirectory $directory): StreamedResponse
    {
        $filters = $this->declaredFilters($request);

        $query = $dispatcher->query(RegistrationExportQuery::class, $this->reach($scope, $filters['brand']), $filters, $this->search($request))
            ->orderBy('submitted_at');

        $dispatcher->dispatch(ExportRegistrations::class, [
            'brand' => $filters['brand'],
            'event' => $filters['event'],
            'status' => $filters['status'],
            'search' => $request->string('search')->toString() ?: null,
        ], (clone $query)->count());

        return response()->streamDownload(function () use ($query, $directory): void {
            $out = fopen('php://output', 'w');

            if ($out === false) {
                return;
            }

            ExcelCsv::begin($out);
            ExcelCsv::put($out, ['id', 'event_id', 'registrant', 'email', 'organization', 'status', 'payment_status', 'submitted_at']);

            $query->chunk(200, function ($chunk) use ($out, $directory): void {
                $registrants = $directory->byIds($this->registrantIds($chunk));

                foreach ($chunk as $registration) {
                    /** @var Registration $registration */
                    /** @var Registrant|null $registrant */
                    $registrant = $registrants->get($registration->registrant_user_id);

                    ExcelCsv::put($out, [
                        $registration->getKey(),
                        $registration->event_id,
                        ExcelCsv::cell($registrant === null ? $registration->registrant_user_id : $registrant->display_name),
                        ExcelCsv::cell($registrant === null ? '' : $registrant->email),
                        ExcelCsv::cell($registration->organization_name),
                        $registration->status->value,
                        $registration->payment_status->value,
                        $registration->submitted_at->toIso8601String(),
                    ]);
                }
            });

            fclose($out);
        }, 'registrations.csv', ['Content-Type' => 'text/csv']);
    }

    /**
     * The row every write and the detail page start from: through
     * `RegistrationsQuery`, so unknown and out-of-scope ids are a 404 and a
     * reader without `view-registrations` a 403 (addendum §5 #3).
     */
    private function registration(ActionDispatcher $dispatcher, ConsoleScope $scope, string $id): Registration
    {
        return $dispatcher->query(RegistrationsQuery::class, $scope->brandIds())->whereKey($id)->firstOrFail();
    }

    /**
     * The brands a list reads: the brand filter, or the whole console reach.
     *
     * @return list<string>
     */
    private function reach(ConsoleScope $scope, ?string $brand): array
    {
        return $brand === null ? $scope->brandIds() : [$brand];
    }

    private function search(Request $request): ?string
    {
        return $request->filled('search') ? $request->string('search')->toString() : null;
    }

    /**
     * @param  iterable<int, Registration>  $registrations
     * @return list<string>
     */
    private function registrantIds(iterable $registrations): array
    {
        $ids = [];

        foreach ($registrations as $registration) {
            $ids[] = $registration->registrant_user_id;
        }

        return array_values(array_unique($ids));
    }

    /**
     * The list's declared filters (P3, `HasDataTableQuery`): the status
     * enum's own cases are the closed set of allowed values. Both the list
     * and the export read this one declaration, so a value the enum does not
     * know never reaches the query from either.
     *
     * `brand` and `event` default to whatever the operator picked in the
     * console shell (ADR-0029) — a default, not a scope, cleared per list
     * with `brand=all` / `event=all`.
     *
     * The two defaults are not independent: the selection's event belongs to
     * the selection's brand, so a query string naming a different brand must
     * not still inherit it. So the event defaults from the selection only
     * while the brand filter still agrees with it.
     *
     * @return array<string, string|null>
     */
    private function declaredFilters(Request $request): array
    {
        $brand = $this->resolveBrandFilter($request);

        return [
            ...$this->resolveFilters($request, [
                'status' => $this->statusValues(),
                // D-REG-20/22: the entry-condition state. For an
                // `operator_checked` condition this filter **is** the
                // worklist — `asserted` is the undecided pile — and it is
                // never a gate: nothing here changes what may be confirmed.
                'condition' => $this->conditionFilterValues(),
                // D-CHK-05: abandoned checkouts are hidden unless asked for.
                'checkout' => ['abandoned'],
            ]),
            'brand' => $brand,
            'event' => $this->resolveEventFilter($request, $brand),
        ];
    }

    /**
     * The entry-condition filter's closed set: the four assertion states
     * plus `none` for "declared nothing at all" (spec §9.1).
     *
     * @return list<string>
     */
    private function conditionFilterValues(): array
    {
        return [
            ...array_map(fn (EntryConditionAssertionState $case): string => $case->value, EntryConditionAssertionState::cases()),
            'none',
        ];
    }

    /**
     * @return list<string>
     */
    private function statusValues(): array
    {
        return array_map(fn (RegistrationStatus $case): string => $case->value, RegistrationStatus::cases());
    }
}
