<?php

declare(strict_types=1);

namespace Konventix\Compliance\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Konventix\Compliance\Actions\ReplacePolicyBindings;
use Konventix\Compliance\Data\CompliancePolicyBindingData;
use Konventix\Compliance\Enums\PolicyBindingKind;
use Konventix\Compliance\Http\Controllers\Api\Concerns\LocatesPolicies;
use Konventix\Compliance\Models\PolicyBinding;
use Konventix\Compliance\Queries\BindablePoliciesQuery;
use Konventix\Compliance\Support\OperatorBrandSlugs;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;

/**
 * `PUT /policies/{policy}/bindings`: the listed bindings become the policy's
 * whole set. `brand` per binding defaults to the policy's own brand; a
 * brand's own policy can only bind for that brand, the operator's text may
 * bind globally (null) or narrow to one brand's target (D-CPL-05).
 */
final class PolicyBindingApiController
{
    use LocatesPolicies;

    #[Endpoint(summary: 'Replace the bindings of a policy', errors: ['validation_failed'], requestShape: ['bindings' => 'object[]'], query: ['brand' => 'string'])]
    #[Returns(shape: [['id' => 'string', 'kind' => 'string', 'targetKey' => 'string', 'brand' => '?string']])]
    public function __invoke(Request $request, string $policy, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->policy($request, $policy, $dispatcher->query(BindablePoliciesQuery::class));

        $validated = Validator::make($request->all(), [
            'bindings' => ['present', 'array', 'max:500'],
            'bindings.*.kind' => ['required', Rule::enum(PolicyBindingKind::class)],
            'bindings.*.targetKey' => ['required', 'string', 'max:64'],
            'bindings.*.brand' => ['nullable', 'string', 'max:255'],
        ])->validate();

        $bindings = [];
        $seen = [];

        foreach ($validated['bindings'] as $i => $item) {
            $kind = PolicyBindingKind::from($item['kind']);

            if (isset($seen[$item['kind']."\0".$item['targetKey']])) {
                throw ValidationException::withMessages(["bindings.{$i}" => 'Duplicate binding: kind and targetKey are already listed.']);
            }

            $seen[$item['kind']."\0".$item['targetKey']] = true;

            if ($kind->isEntity() && ! str($item['targetKey'])->isUlid()) {
                throw ValidationException::withMessages(["bindings.{$i}.targetKey" => 'An entity target must be a ULID.']);
            }

            $brandId = $this->bindingBrandId($model->brand_id, array_key_exists('brand', $item) ? $item['brand'] : false, "bindings.{$i}.brand");
            $bindings[] = ['kind' => $kind, 'targetKey' => $item['targetKey'], 'brandId' => $brandId];
        }

        /** @var list<PolicyBinding> $set */
        $set = $dispatcher->dispatch(ReplacePolicyBindings::class, $model, $bindings);
        // map-ok: the brand ids of the bindings, handed to `slugsOf`; nothing is serialized here.
        $slugs = app(OperatorBrandSlugs::class)->slugsOf(array_values(array_filter(array_map(fn (PolicyBinding $b): ?string => $b->brand_id, $set))));

        return response()->json(['data' => array_map(
            fn (PolicyBinding $b): array => CompliancePolicyBindingData::ofModel($b, $b->brand_id === null ? null : ($slugs[$b->brand_id] ?? null))->toArray(),
            $set,
        )]);
    }

    /**
     * @param  string|null|false  $slug  false = not given
     */
    private function bindingBrandId(?string $policyBrandId, string|null|false $slug, string $field): ?string
    {
        if ($slug === false) {
            return $policyBrandId;
        }

        $brandId = $slug === null || $slug === '' ? null : $this->bodyBrandId($slug, $field);

        if ($policyBrandId !== null && $brandId !== $policyBrandId) {
            throw ValidationException::withMessages([$field => 'A brand\'s own policy can only bind for that brand.']);
        }

        return $brandId;
    }
}
