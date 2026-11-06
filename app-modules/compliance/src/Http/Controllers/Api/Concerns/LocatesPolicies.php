<?php

declare(strict_types=1);

namespace Konventix\Compliance\Http\Controllers\Api\Concerns;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Compliance\Models\Policy;
use Konventix\Compliance\Support\OperatorBrandSlugs;
use Konventix\Platform\Operators\ConsoleScope;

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
    /** @param  Builder<Policy>  $visible  the route's finder Query (step-5 Task 6 ruling 2) */
    private function policy(Request $request, string $policy, Builder $visible): Policy
    {
        if (Str::isUlid($policy)) {
            $visible->whereKey($policy);
        } elseif (str_starts_with($policy, 'slug:') && strlen($policy) > 5) {
            $brand = $request->query('brand');
            $brandId = is_string($brand) && $brand !== '' ? $this->brandId($brand) : null;
            $visible->where('slug', substr($policy, 5))
                ->when($brandId === null, fn ($q) => $q->whereNull('brand_id'), fn ($q) => $q->where('brand_id', $brandId));
        } else {
            abort(404);
        }

        return $visible->firstOrFail();
    }

    /**
     * The operator-only reads (subject requests, audit trail): their
     * capabilities cannot be held by a brand-scoped role, and a token that is
     * not operator-level is refused here as well, so it never depends on how
     * a role was granted.
     */
    private function requireOperatorLevel(): void
    {
        if (! app(ConsoleScope::class)->allBrandsAllowed()) {
            throw new AuthorizationException('Only an operator-level token may read this.');
        }
    }

    /** A brand slug of this operator inside the token's scope, else 404 (a brand it may not see does not exist for it). */
    private function brandId(string $slug): string
    {
        $brandId = app(OperatorBrandSlugs::class)->idFor($slug);

        if ($brandId === null || ! app(ConsoleScope::class)->allows($brandId)) {
            abort(404, 'No such brand.');
        }

        return $brandId;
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

        $brandId = app(OperatorBrandSlugs::class)->idFor($slug);

        if ($brandId === null || ! app(ConsoleScope::class)->allows($brandId)) {
            throw ValidationException::withMessages([$field => "No brand with the slug [{$slug}]."]);
        }

        return $brandId;
    }
}
