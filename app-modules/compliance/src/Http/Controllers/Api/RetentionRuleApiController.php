<?php

declare(strict_types=1);

namespace Konventix\Compliance\Http\Controllers\Api;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Konventix\Compliance\Actions\CreateRetentionRule;
use Konventix\Compliance\Actions\UpdateRetentionRule;
use Konventix\Compliance\Data\ComplianceRetentionCategoryData;
use Konventix\Compliance\Data\ComplianceRetentionClockData;
use Konventix\Compliance\Data\ComplianceRetentionRuleData;
use Konventix\Compliance\Http\Controllers\Api\Concerns\LocatesPolicies;
use Konventix\Compliance\Models\RetentionClock;
use Konventix\Compliance\Models\RetentionRule;
use Konventix\Compliance\Queries\RetentionClocksQuery;
use Konventix\Compliance\Queries\RetentionRulesQuery;
use Konventix\Compliance\Retention\RetentionCategoryRegistry;
use Konventix\Compliance\Retention\RetentionRuleRules;
use Konventix\Compliance\Support\OperatorBrandSlugs;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * How long each category of data may be kept (ADR-0029, #740): the console's
 * retention screen (`Admin\RetentionRuleController`) over the same Query,
 * Actions and rules (`RetentionRuleRules`, which holds #698: only a category
 * a module discharges, on its clock). A token sees its brands' rules and the
 * operator-wide ones; the Queries do not know operators, so the finders here
 * also restrict to the token's own brands (another operator's rules are 404).
 *
 * Writing a rule changes how long personal data is kept: a shorter period
 * deletes sooner at the next sweep. `brand` is a slug; null is the
 * operator-wide rule, which only an operator-level token may write.
 */
final class RetentionRuleApiController
{
    use LocatesPolicies;

    #[Endpoint(summary: 'List the retention rules a token may read', query: ['brand' => 'string', 'limit' => 'int', 'cursor' => 'string'])]
    #[Returns(list: true, data: ComplianceRetentionRuleData::class)]
    public function index(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $brand = $request->query('brand');
        $brandId = is_string($brand) && $brand !== '' ? $this->brandId($brand) : null;

        $page = $this->inScope($dispatcher->query(RetentionRulesQuery::class, $brandId))
            ->orderBy('data_category')
            ->orderBy('id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));
        $slugs = app(OperatorBrandSlugs::class);

        return ListEnvelope::from($page, fn (RetentionRule $rule): array => ComplianceRetentionRuleData::ofModel($rule, $slugs->slugOf($rule->brand_id))->toArray());
    }

    /** The categories a rule may name, and the clock each one needs. */
    #[Endpoint(summary: 'List the categories a retention rule may name, with their clock')]
    #[Returns(list: true, data: ComplianceRetentionCategoryData::class)]
    public function categories(ActionDispatcher $dispatcher, RetentionCategoryRegistry $registry): JsonResponse
    {
        $dispatcher->query(RetentionRulesQuery::class);
        $items = [];

        foreach ($registry->all() as $category => $clock) {
            $items[] = (new ComplianceRetentionCategoryData($category, $clock->value))->toArray();
        }

        return response()->json(['data' => $items, 'meta' => ['count' => count($items)], 'links' => ['next' => null]]);
    }

    /** The running clocks: the concluded events whose event-scoped rules are counting. */
    #[Endpoint(summary: 'List the running retention clocks of concluded events', query: ['brand' => 'string', 'limit' => 'int', 'cursor' => 'string'])]
    #[Returns(list: true, data: ComplianceRetentionClockData::class)]
    public function clocks(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $brand = $request->query('brand');
        $brandId = is_string($brand) && $brand !== '' ? $this->brandId($brand) : null;

        $page = $dispatcher->query(RetentionClocksQuery::class)
            ->whereIn('brand_id', app(ConsoleScope::class)->brandIds())
            ->when($brandId !== null, fn (Builder $query) => $query->where('brand_id', $brandId))
            ->orderByDesc('concluded_at')
            ->orderBy('id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));
        $slugs = app(OperatorBrandSlugs::class);

        return ListEnvelope::from($page, fn (RetentionClock $clock): array => ComplianceRetentionClockData::ofModel($clock, $slugs->slugOf($clock->brand_id))->toArray());
    }

    /**
     * 409 when the scope already has a rule for the category (one rule per
     * category and brand, enforced by the database too).
     */
    #[Endpoint(summary: 'Create a retention rule', errors: ['validation_failed', 'http_409'], requestShape: ['dataCategory' => 'string', 'retentionMonths' => 'int', 'clockStart' => 'string', 'description' => '?string', 'active' => 'bool', 'brand' => '?string'])]
    #[Returns(data: ComplianceRetentionRuleData::class, status: 201)]
    public function store(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        // The capability first: a token without it gets 403 before validation.
        $dispatcher->query(RetentionRulesQuery::class);

        $attributes = $this->validated($request);
        $attributes['brand_id'] = $this->bodyBrandId($request->input('brand'));

        try {
            $rule = $dispatcher->dispatch(CreateRetentionRule::class, $attributes);
        } catch (UniqueConstraintViolationException) {
            abort(409, 'There is already a retention rule for this category in this scope.');
        }

        return response()->json(['data' => ComplianceRetentionRuleData::ofModel($rule, app(OperatorBrandSlugs::class)->slugOf($rule->brand_id))->toArray()], 201);
    }

    /** Replaces the rule as sent; `brand` left out keeps its scope. */
    #[Endpoint(summary: 'Replace a retention rule', errors: ['validation_failed', 'http_409'], requestShape: ['dataCategory' => 'string', 'retentionMonths' => 'int', 'clockStart' => 'string', 'description' => '?string', 'active' => 'bool', 'brand' => '?string'])]
    #[Returns(data: ComplianceRetentionRuleData::class)]
    public function update(Request $request, string $rule, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->inScope($dispatcher->query(RetentionRulesQuery::class, null, true))->whereKey($rule)->firstOrFail();

        $attributes = $this->validated($request, $model);
        $attributes['brand_id'] = $request->has('brand') ? $this->bodyBrandId($request->input('brand')) : $model->brand_id;

        try {
            $updated = $dispatcher->dispatch(UpdateRetentionRule::class, $model, $attributes);
        } catch (UniqueConstraintViolationException) {
            abort(409, 'There is already a retention rule for this category in this scope.');
        }

        return response()->json(['data' => ComplianceRetentionRuleData::ofModel($updated, app(OperatorBrandSlugs::class)->slugOf($updated->brand_id))->toArray()]);
    }

    /**
     * The operator-wide rules and those of the token's brands, so another
     * operator's brand rules do not exist for it.
     *
     * @param  Builder<RetentionRule>  $query
     * @return Builder<RetentionRule>
     */
    private function inScope(Builder $query): Builder
    {
        return $query->where(fn (Builder $inner) => $inner->whereNull('brand_id')->orWhereIn('brand_id', app(ConsoleScope::class)->brandIds()));
    }

    /**
     * The console's rules (`RetentionRuleRules`) over the camelCase body; the
     * errors come back under the camelCase names.
     *
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?RetentionRule $existing = null): array
    {
        $names = ['data_category' => 'dataCategory', 'retention_months' => 'retentionMonths', 'clock_start' => 'clockStart', 'description' => 'description', 'active' => 'active'];
        $input = [];

        foreach ($names as $snake => $camel) {
            if ($request->has($camel)) {
                $input[$snake] = $request->input($camel);
            }
        }

        $validator = Validator::make($input, app(RetentionRuleRules::class)->rules((string) ($input['data_category'] ?? ''), $existing));

        if ($validator->fails()) {
            $errors = [];

            foreach ($validator->errors()->messages() as $key => $messages) {
                $errors[$names[$key] ?? $key] = array_map(fn (string $message): string => str_replace(str_replace('_', ' ', $key), $names[$key] ?? $key, $message), $messages);
            }

            throw ValidationException::withMessages($errors);
        }

        /** @var array<string, mixed> */
        return $validator->validated();
    }
}
