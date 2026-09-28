<?php

declare(strict_types=1);

namespace Konventix\Platform\Operators;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * Which brands this console request may see, and as whom (#163 option A,
 * design §3). Resolved once per request by `ResolveConsoleScope` after
 * authentication:
 *
 * - an **operator user** holds a role at operator scope; they see every
 *   brand of the operator and may pick "All brands";
 * - a **brand user** holds roles only at brand scope; they see the brands
 *   they hold a role on, always work inside one of them, and the spatie
 *   team id is that brand for the rest of the request.
 *
 * Scoped per request (bound `scoped` in PlatformServiceProvider) so an
 * Octane worker never carries one user's brands into the next request.
 * Never merges the two scopes: one team id per request (ADR-0029).
 */
final class ConsoleScope
{
    public const KIND_OPERATOR = 'operator';

    public const KIND_BRAND = 'brand';

    private ?string $kind = null;

    private ?string $operatorId = null;

    /** @var list<string> */
    private array $brandIds = [];

    /** @var Collection<int, Brand>|null */
    private ?Collection $brands = null;

    public function resolve(Operator $operator, ?Authenticatable $user): void
    {
        $this->operatorId = (string) $operator->getKey();
        $this->kind = null;
        $this->brands = null;

        $operatorBrandIds = array_values(array_map(
            strval(...),
            Brand::query()->where('operator_id', $operator->getKey())->orderBy('name')->pluck('id')->all(),
        ));

        if ($user === null) {
            // A guest on the admin host (login page): nothing to classify,
            // but the operator's brands are still the widest possible view.
            $this->brandIds = $operatorBrandIds;

            return;
        }

        $teamKey = (string) config('permission.column_names.team_foreign_key');

        /** @var list<string> $scopeIds */
        $scopeIds = DB::table((string) config('permission.table_names.model_has_roles'))
            ->where('model_type', $user->getMorphClass())
            ->where('model_id', $user->getAuthIdentifier())
            ->distinct()
            ->pluck($teamKey)
            ->map(strval(...))
            ->all();

        if (in_array($this->operatorId, $scopeIds, true)) {
            $this->kind = self::KIND_OPERATOR;
            $this->brandIds = $operatorBrandIds;

            return;
        }

        $held = array_values(array_intersect($operatorBrandIds, $scopeIds));

        if ($held === []) {
            $this->brandIds = [];

            return;
        }

        $this->kind = self::KIND_BRAND;
        $this->brandIds = $held;
    }

    public function isResolved(): bool
    {
        return $this->kind !== null;
    }

    public function kind(): ?string
    {
        return $this->kind;
    }

    public function isOperatorUser(): bool
    {
        return $this->kind === self::KIND_OPERATOR;
    }

    public function allBrandsAllowed(): bool
    {
        return $this->isOperatorUser();
    }

    public function operatorId(): ?string
    {
        return $this->operatorId;
    }

    /**
     * @return list<string>
     */
    public function brandIds(): array
    {
        return $this->brandIds;
    }

    public function allows(string $brandId): bool
    {
        return in_array($brandId, $this->brandIds, true);
    }

    /**
     * @return Collection<int, Brand>
     */
    public function brands(): Collection
    {
        // A guest's brandIds() still hold the operator's brands (the query
        // hatch needs them), but there is nobody to show a picker to.
        if ($this->kind === null || $this->brandIds === []) {
            return new Collection;
        }

        // Memoised: a console page asks for the picker, the name map and the
        // options in one request; resolve() resets it.
        return $this->brands ??= Brand::query()->whereIn('id', $this->brandIds)->orderBy('name')->get(['id', 'name']);
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    public function brandOptions(): array
    {
        if ($this->kind === null) {
            return [];
        }

        return array_values($this->brands()
            ->map(fn (Brand $brand): array => ['id' => (string) $brand->getKey(), 'name' => $brand->name])
            ->all());
    }

    /**
     * @return array<string, string>
     */
    public function brandNames(): array
    {
        if ($this->kind === null) {
            return [];
        }

        $names = [];

        foreach ($this->brands() as $brand) {
            $names[(string) $brand->getKey()] = $brand->name;
        }

        return $names;
    }

    public function brand(string $brandId): ?Brand
    {
        if (! $this->allows($brandId)) {
            return null;
        }

        return Brand::query()->find($brandId);
    }
}
