<?php

declare(strict_types=1);

namespace Konventix\Compliance\Http\Controllers\Api;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Compliance\Actions\CreatePolicy;
use Konventix\Compliance\Actions\UpdatePolicy;
use Konventix\Compliance\Data\PolicyData;
use Konventix\Compliance\Http\Controllers\Api\Concerns\LocatesPolicies;
use Konventix\Compliance\Queries\ManagedPoliciesQuery;
use Konventix\Compliance\Support\OperatorBrandSlugs;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;

final class PolicyController
{
    use LocatesPolicies;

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
