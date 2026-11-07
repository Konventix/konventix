<?php

declare(strict_types=1);

namespace Konventix\Compliance\Http\Controllers\Api;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Compliance\Actions\CreatePolicy;
use Konventix\Compliance\Actions\UpdatePolicy;
use Konventix\Compliance\Data\CompliancePolicyBindingData;
use Konventix\Compliance\Data\CompliancePolicyData;
use Konventix\Compliance\Data\CompliancePolicyVersionData;
use Konventix\Compliance\Data\PolicyData;
use Konventix\Compliance\Enums\PolicyVersionState;
use Konventix\Compliance\Http\Controllers\Api\Concerns\LocatesPolicies;
use Konventix\Compliance\Models\Policy;
use Konventix\Compliance\Queries\ManagedPoliciesQuery;
use Konventix\Compliance\Queries\ViewablePoliciesQuery;
use Konventix\Compliance\Support\OperatorBrandSlugs;
use Konventix\Compliance\Support\PolicyConsoleReader;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Models\Scopes\BrandScope;

final class PolicyController
{
    use LocatesPolicies;

    /**
     * The console's policy list (`PoliciesAdminQuery`) for a token: its
     * brands' texts, the operator-wide ones for an operator-level token.
     * `brand` is a brand slug (the operator's own texts stay listed under it),
     * `search` matches name and slug.
     */
    #[Endpoint(summary: 'List the policies a token may read, with the published version of each', query: ['brand' => 'string', 'search' => 'string', 'limit' => 'int', 'cursor' => 'string'])]
    #[Returns(list: true, data: CompliancePolicyData::class)]
    public function index(Request $request, ActionDispatcher $dispatcher, PolicyConsoleReader $reader): JsonResponse
    {
        $brand = $request->query('brand');
        $brandId = is_string($brand) && $brand !== '' ? $this->brandId($brand) : null;
        $search = $request->query('search');

        $page = $dispatcher->query(ViewablePoliciesQuery::class, $brandId, is_string($search) && $search !== '' ? $search : null)
            ->orderBy('name')
            ->orderBy('id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        $versions = $reader->versionsByPolicy(array_values(array_map(fn (Policy $policy): string => (string) $policy->getKey(), $page->items())));
        $slugs = app(OperatorBrandSlugs::class);

        return ListEnvelope::from($page, function (Policy $policy) use ($versions, $slugs): array {
            $published = $versions->get($policy->getKey(), collect())->firstWhere('state', PolicyVersionState::Published);

            return CompliancePolicyData::ofModel(
                $policy,
                $slugs->slugOf($policy->brand_id),
                $published === null ? null : CompliancePolicyVersionData::ofModel($published),
            )->toArray();
        });
    }

    /** One policy with its versions (no text: read one version for that) and where it applies. */
    #[Endpoint(summary: 'Show a policy with its versions and bindings', query: ['brand' => 'string'])]
    #[Returns(data: CompliancePolicyData::class)]
    public function show(Request $request, string $policy, ActionDispatcher $dispatcher, PolicyConsoleReader $reader): JsonResponse
    {
        $model = $this->policy($request, $policy, $dispatcher->query(ViewablePoliciesQuery::class));
        $versions = $reader->versionsOf($model);
        $slugs = app(OperatorBrandSlugs::class);
        $bindings = $model->bindings()->withoutGlobalScope(BrandScope::class)->orderBy('kind')->orderBy('target_key')->get();
        $bindingSlugs = $slugs->slugsOf(array_values(array_filter(array_map(fn ($b): ?string => $b->brand_id, $bindings->all()))));
        $published = $versions->firstWhere('state', PolicyVersionState::Published);

        return response()->json(['data' => CompliancePolicyData::ofModel(
            $model,
            $slugs->slugOf($model->brand_id),
            $published === null ? null : CompliancePolicyVersionData::ofModel($published),
            array_values(array_map(fn ($v): CompliancePolicyVersionData => CompliancePolicyVersionData::ofModel($v), $versions->all())),
            array_values(array_map(fn ($b): CompliancePolicyBindingData => CompliancePolicyBindingData::ofModel($b, $b->brand_id === null ? null : ($bindingSlugs[$b->brand_id] ?? null)), $bindings->all())),
        )->toArray()]);
    }

    /**
     * Create or update by (brand, slug): 201 for a new policy, 200 for an
     * existing one (its name is updated). `brand` is a brand slug, or null
     * for the operator's own text. Two concurrent creations of one slug meet
     * the unique index; the loser gets a 409 and retries as an update.
     */
    #[Endpoint(summary: 'Create a policy, or answer the one with the same slug', errors: ['validation_failed', 'http_409'], request: PolicyData::class, query: ['brand' => 'string'])]
    #[Returns(shape: ['id' => 'string', 'slug' => 'string', 'name' => 'string', 'brand' => '?string'], status: 201)]
    public function store(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $visible = $dispatcher->query(ManagedPoliciesQuery::class);

        $request->validate(['brand' => ['nullable', 'string', 'max:255']]);
        $brandId = $this->bodyBrandId($request->input('brand'));
        $data = PolicyData::validateAndCreate($request->only(['name', 'slug']));

        $existing = (clone $visible)
            ->where('slug', $data->slug)
            ->when($brandId === null, fn ($q) => $q->whereNull('brand_id'), fn ($q) => $q->where('brand_id', $brandId))
            ->first();

        try {
            $policy = $existing === null
                ? $dispatcher->dispatch(CreatePolicy::class, $brandId, $data)
                : $dispatcher->dispatch(UpdatePolicy::class, $existing, $data);
        } catch (UniqueConstraintViolationException) {
            abort(409, 'A policy with this slug was created concurrently; retry.');
        }

        return response()->json(['data' => [
            'id' => (string) $policy->getKey(),
            'slug' => $policy->slug,
            'name' => $policy->name,
            'brand' => app(OperatorBrandSlugs::class)->slugOf($policy->brand_id),
        ]], $existing === null ? 201 : 200);
    }
}
