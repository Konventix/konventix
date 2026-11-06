<?php

declare(strict_types=1);

namespace Konventix\Compliance\Http\Controllers\Admin;

use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Compliance\Actions\CreateRetentionRule;
use Konventix\Compliance\Actions\UpdateRetentionRule;
use Konventix\Compliance\Enums\RetentionClockStart;
use Konventix\Compliance\Models\RetentionRule;
use Konventix\Compliance\Queries\RetentionClocksQuery;
use Konventix\Compliance\Queries\RetentionRulesQuery;
use Konventix\Compliance\Retention\RetentionCategoryRegistry;
use Konventix\Platform\Authorization\ActionDispatcher;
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

    public function index(Request $request, ConsoleScope $scope, ActionDispatcher $dispatcher): Response
    {
        $brandNames = $scope->brandNames();

        // D-SEL-01: the brand filter defaults from the console selection; an
        // operator-wide rule applies to every brand, so it stays listed.
        $brand = $this->resolveBrandFilter($request);

        return Inertia::render('admin/retention/Index', [
            // A brand user sees their brand's rules and the operator-wide
            // ones (read-only for them), never a sibling brand's (#163).
            // RetentionRule is not BelongsToBrand — a null brand is the
            // operator-wide rule — so the scope is stated here.
            'rules' => $dispatcher->query(RetentionRulesQuery::class, $brand)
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
            // #698: only the categories a module discharges; the clock is the
            // one its listener acts on.
            'categories' => collect(app(RetentionCategoryRegistry::class)->all())
                ->map(fn (RetentionClockStart $clock, string $category): array => ['value' => $category, 'clockStart' => $clock->value])
                ->values()
                ->all(),
            // How many events have concluded and are therefore counting.
            'clocks' => $dispatcher->query(RetentionClocksQuery::class)->count(),
        ]);
    }

    public function store(Request $request, ActionDispatcher $dispatcher, RetentionCategoryRegistry $registry): RedirectResponse
    {
        // The capability first, as the gate was: a person without it gets 403
        // before validation.
        $dispatcher->query(RetentionRulesQuery::class);

        $dispatcher->dispatch(CreateRetentionRule::class, $this->validated($request, $registry));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Retention rule created.')]);

        return back();
    }

    public function update(Request $request, string $rule, ActionDispatcher $dispatcher, RetentionCategoryRegistry $registry): RedirectResponse
    {
        // The rule being rewritten must be one this console user may write
        // (#163): a held brand's, or any rule for an operator user.
        $model = $dispatcher->query(RetentionRulesQuery::class, null, true)->whereKey($rule)->firstOrFail();

        $dispatcher->dispatch(UpdateRetentionRule::class, $model, $this->validated($request, $registry, $model));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Retention rule saved.')]);

        return back();
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, RetentionCategoryRegistry $registry, ?RetentionRule $existing = null): array
    {
        // #698: a category nobody discharges would save, show as active and
        // delete nothing. A rule that already exists keeps the category it
        // has, so rows from before this check stay editable (switching one
        // off, say) — only a changed or new category must be a known one.
        $category = (string) $request->input('data_category');
        $keepsLegacyRow = $existing !== null
            && $existing->data_category === $category
            && ! $registry->has($category);

        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'brand_id' => ['nullable', 'ulid', new VisibleBrand],
            'data_category' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9]+(\-[a-z0-9]+)*(\.[a-z0-9]+(\-[a-z0-9]+)*)+$/',
                $keepsLegacyRow ? 'in:'.$category : Rule::in(array_keys($registry->all()))],
            // A zero-month rule would delete on the next sweep, which is
            // never what someone means by "set a retention period".
            'retention_months' => ['required', 'integer', 'min:1', 'max:600'],
            // The clock a category's listener acts on is the only one that
            // deletes anything (see `RetentionCategoryRegistry`).
            'clock_start' => ['required', 'in:record_age,event_concluded',
                function (string $attribute, mixed $value, Closure $fail) use ($registry, $existing, $category): void {
                    $expected = $registry->clockStartOf($category);

                    if ($expected !== null && $value !== $expected->value && ! ($existing?->data_category === $category && $existing->clock_start->value === $value)) {
                        $fail(__('This category only works with the clock ":clock".', ['clock' => __($expected === RetentionClockStart::RecordAge ? 'Age of each record' : 'End of the event')]));
                    }
                }],
            'description' => ['nullable', 'string', 'max:255'],
            'active' => ['required', 'boolean'],
        ]);

        return $validated;
    }
}
