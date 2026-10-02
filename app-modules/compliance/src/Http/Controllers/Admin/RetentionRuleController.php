<?php

declare(strict_types=1);

namespace Konventix\Compliance\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Compliance\Enums\Permission;
use Konventix\Compliance\Enums\RetentionClockStart;
use Konventix\Compliance\Models\RetentionClock;
use Konventix\Compliance\Models\RetentionRule;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Rules\VisibleBrand;

/**
 * Operator console: how long each category of data may be kept (ADR-0029).
 *
 * The screen shows what the sweep will do, not what it did — including the
 * cutoff each rule currently implies, because "36 months" and "everything
 * before 2023-08-17" are the same fact and only one of them is checkable at a
 * glance.
 *
 * Rules are administered here and nowhere else: a category with two rules
 * would be two answers to one legal question, which the unique index refuses
 * at the database as well.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
class RetentionRuleController
{
    use HasDataTableQuery;

    public function index(Request $request, ConsoleScope $scope): Response
    {
        Gate::authorize(Permission::ManageRetentionRules->value);

        $brandNames = $scope->brandNames();

        // D-SEL-01: the brand filter defaults from the console selection; an
        // operator-wide rule applies to every brand, so it stays listed.
        $brand = $this->resolveBrandFilter($request);

        return Inertia::render('admin/retention/Index', [
            // A brand user sees their brand's rules and the operator-wide
            // ones (read-only for them), never a sibling brand's (#163).
            // RetentionRule is not BelongsToBrand — a null brand is the
            // operator-wide rule — so the scope is stated here.
            'rules' => RetentionRule::query()
                ->when(! $scope->allBrandsAllowed(), fn ($query) => $query->where(
                    fn ($inner) => $inner->whereNull('brand_id')->orWhereIn('brand_id', $scope->brandIds()),
                ))
                ->when($brand !== null, fn ($query) => $query->where(
                    fn ($inner) => $inner->whereNull('brand_id')->orWhere('brand_id', $brand),
                ))
                ->orderBy('data_category')
                ->get()
                ->map(fn (RetentionRule $rule): array => [
                    'id' => $rule->getKey(),
                    'dataCategory' => $rule->data_category,
                    'retentionMonths' => $rule->retention_months,
                    'clockStart' => $rule->clock_start->value,
                    'description' => $rule->description,
                    'active' => $rule->active,
                    // Null brand is the operator-wide rule, not a missing one.
                    'brandName' => $rule->brand_id === null
                        ? null
                        : ($brandNames[$rule->brand_id] ?? $rule->brand_id),
                    'brandId' => $rule->brand_id,
                    // What the next sweep would use. Only meaningful for
                    // record-age rules; an event-scoped one has a cutoff per
                    // event, shown as the clock count instead.
                    'currentCutoff' => $rule->clock_start === RetentionClockStart::RecordAge
                        ? now()->subMonths($rule->retention_months)->toDateString()
                        : null,
                ])->all(),
            'brands' => $this->brandOptions(),
            // Operator-wide rules are an operator user's to write (#370).
            'canManageOperatorWide' => $scope->allBrandsAllowed(),
            'filters' => ['brand' => $brand],
            'clockStarts' => array_column(RetentionClockStart::cases(), 'value'),
            // How many events have concluded and are therefore counting.
            'clocks' => RetentionClock::query()->count(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize(Permission::ManageRetentionRules->value);

        $validated = $this->validated($request);

        RetentionRule::query()->create($validated);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Retention rule created.')]);

        return back();
    }

    public function update(Request $request, string $rule): RedirectResponse
    {
        Gate::authorize(Permission::ManageRetentionRules->value);

        /** @var RetentionRule $model */
        $model = RetentionRule::query()->findOrFail($rule);

        // The rule being rewritten must be one this console user may see
        // (#163): a held brand's, or the operator-wide one for an operator user.
        $scope = app(ConsoleScope::class);
        abort_unless($model->brand_id === null ? $scope->allBrandsAllowed() : $scope->allows($model->brand_id), 404);

        $model->forceFill($this->validated($request))->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Retention rule saved.')]);

        return back();
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'brand_id' => ['nullable', 'ulid', new VisibleBrand],
            'data_category' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9]+(\-[a-z0-9]+)*(\.[a-z0-9]+(\-[a-z0-9]+)*)+$/'],
            // A zero-month rule would delete on the next sweep, which is
            // never what someone means by "set a retention period".
            'retention_months' => ['required', 'integer', 'min:1', 'max:600'],
            'clock_start' => ['required', 'in:record_age,event_concluded'],
            'description' => ['nullable', 'string', 'max:255'],
            'active' => ['required', 'boolean'],
        ]);

        // No brand is the operator-wide rule: a brand user may not write it (#163).
        abort_unless(($validated['brand_id'] ?? null) !== null || app(ConsoleScope::class)->allBrandsAllowed(), 403);

        return $validated;
    }
}
