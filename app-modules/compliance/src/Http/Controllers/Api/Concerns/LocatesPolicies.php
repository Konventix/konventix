<?php

declare(strict_types=1);

namespace Konventix\Compliance\Http\Controllers\Api\Concerns;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Compliance\Models\Policy;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\OperatorContext;

/**
 * The operator-level addressing the policy endpoints share (no `{brand}` in
 * the path): a policy belongs to one brand of the operator, or to the
 * operator itself (`brand_id` null).
 *
 * `{policy}` is a ULID or `slug:<slug>`. A slug is unique per (brand, slug)
 * only, so `slug:terms` alone is ambiguous across brands: without a
 * `?brand=<slug>` query parameter it names the operator-wide policy, with
 * one it names that brand's policy. It never falls through to "the only
 * brand that has one" — a caller must not be handed a different text because
 * a second brand created the same slug later.
 *
 * Visibility follows the token's console scope: an operator token sees every
 * brand's policies and the operator-wide ones, a brand token only its own
 * brand's (operator-wide texts do not exist for it, 404, and it may not write
 * one, 403).
 */
trait LocatesPolicies
{
    private function policy(Request $request, string $policy): Policy
    {
        $query = $this->visiblePolicies();

        if (Str::isUlid($policy)) {
            $query->whereKey($policy);
        } elseif (str_starts_with($policy, 'slug:') && strlen($policy) > 5) {
            $brand = $request->query('brand');
            $brandId = is_string($brand) && $brand !== '' ? $this->brandId($brand) : null;
            $query->where('slug', substr($policy, 5))
                ->when($brandId === null, fn ($q) => $q->whereNull('brand_id'), fn ($q) => $q->where('brand_id', $brandId));
        } else {
            abort(404);
        }

        return $query->firstOrFail();
    }

    /** @return Builder<Policy> */
    private function visiblePolicies(): Builder
    {
        return Policy::withoutBrandScope()->where(function ($query): void {
            $query->whereIn('brand_id', app(ConsoleScope::class)->brandIds());

            if (app(ConsoleScope::class)->allBrandsAllowed()) {
                $query->orWhereNull('brand_id');
            }
        });
    }

    /** A brand slug of this operator inside the token's scope, else 404 (a brand it may not see does not exist for it). */
    private function brandId(string $slug): string
    {
        $brand = Brand::query()->where('operator_id', app(OperatorContext::class)->current()?->getKey())->where('slug', $slug)->first();

        if ($brand === null || ! app(ConsoleScope::class)->allows((string) $brand->getKey())) {
            abort(404, 'No such brand.');
        }

        return (string) $brand->getKey();
    }

    /**
     * The `brand` field of a request body: a slug, or null for the operator's
     * own text. An unknown (or out-of-scope) slug is a validation error on
     * the field; null needs an operator-level token.
     */
    private function bodyBrandId(?string $slug, string $field = 'brand'): ?string
    {
        if ($slug === null || $slug === '') {
            if (! app(ConsoleScope::class)->allBrandsAllowed()) {
                throw new AuthorizationException('Only an operator-level token may write the operator\'s own texts.');
            }

            return null;
        }

        $brand = Brand::query()->where('operator_id', app(OperatorContext::class)->current()?->getKey())->where('slug', $slug)->first();

        if ($brand === null || ! app(ConsoleScope::class)->allows((string) $brand->getKey())) {
            throw ValidationException::withMessages([$field => "No brand with the slug [{$slug}]."]);
        }

        return (string) $brand->getKey();
    }
}
