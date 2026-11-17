<?php

declare(strict_types=1);

namespace Konventix\Platform\Operators;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use LogicException;

/**
 * Which brands this console request may see, and as whom (#163 option A,
 * design §3). Resolved once per request by `ResolveConsoleScope` after
 * authentication:
 *
 * - an **operator user** holds a role at operator scope; they see every
 *   brand of the operator and may pick "All brands";
 * - a **brand user** holds roles only at brand scope. The brands they hold
 *   a role on (`heldBrandIds()`) exist only for the selection bar and for
 *   coercing the selection; their data reach — `brandIds()`, `allows()`,
 *   `brand()`, `brands()`, `brandOptions()`, `brandNames()` and the query
 *   hatch — is the one ACTIVE brand `ResolveConsoleScope` activates after
 *   coercion, and the spatie team id is that brand for the rest of the
 *   request.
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

    /** @var list<string> Every brand of the operator, by name. */
    private array $operatorBrandIds = [];

    /** @var array<string, string> Every brand of the operator, id => name, by name. */
    private array $operatorBrandNames = [];

    /** @var list<string> A brand user's brands with a role, by name. */
    private array $heldBrandIds = [];

    /** @var list<string> The held brands whose roles grant console entry, by name. */
    private array $enterableBrandIds = [];

    private ?string $activeBrandId = null;

    /** Resolved without a user (the login page on the admin host). */
    private bool $guest = false;

    private ?Authenticatable $user = null;

    /** Memo of {@see operatorMayEnter()}; null until asked. */
    private ?bool $operatorMayEnter = null;

    /** @var Collection<int, Brand>|null */
    private ?Collection $brands = null;

    public function resolve(Operator $operator, ?Authenticatable $user): void
    {
        $this->operatorId = (string) $operator->getKey();
        $this->kind = null;
        $this->brands = null;
        $this->heldBrandIds = [];
        $this->enterableBrandIds = [];
        $this->activeBrandId = null;
        $this->guest = $user === null;
        $this->user = $user;
        $this->operatorMayEnter = null;

        // One read of id and name: the picker, the name map and the options
        // all derive from it.
        $this->operatorBrandNames = [];
        $this->operatorBrandIds = [];

        foreach (Brand::query()->where('operator_id', $operator->getKey())->orderBy('name')->get(['id', 'name']) as $brand) {
            $this->operatorBrandNames[(string) $brand->getKey()] = (string) $brand->name;
            $this->operatorBrandIds[] = (string) $brand->getKey();
        }

        if ($user === null) {
            // A guest on the admin host (login page): nothing to classify,
            // but the operator's brands are still the widest possible view.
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

            return;
        }

        $held = array_values(array_intersect($this->operatorBrandIds, $scopeIds));

        if ($held === []) {
            return;
        }

        $this->kind = self::KIND_BRAND;
        $this->heldBrandIds = $held;

        $this->enterableBrandIds = array_values(array_intersect($held, $this->scopesGrantingEntry($user, $held)));
    }

    /**
     * Which of `$scopeIds` hold a role of `$user` that grants console entry:
     * one query over model_has_roles → role_has_permissions → permissions
     * (#163, I3).
     *
     * @param  list<string>  $scopeIds
     * @return list<string>
     */
    private function scopesGrantingEntry(Authenticatable $user, array $scopeIds): array
    {
        $teamKey = (string) config('permission.column_names.team_foreign_key');
        $tables = config('permission.table_names');
        $roleKey = (string) (config('permission.column_names.role_pivot_key') ?? 'role_id');
        $permissionKey = (string) (config('permission.column_names.permission_pivot_key') ?? 'permission_id');

        return array_values(DB::table((string) $tables['model_has_roles'].' as mhr')
            ->join((string) $tables['role_has_permissions'].' as rhp', "rhp.{$roleKey}", '=', "mhr.{$roleKey}")
            ->join((string) $tables['permissions'].' as p', 'p.id', '=', "rhp.{$permissionKey}")
            ->where('mhr.model_type', $user->getMorphClass())
            ->where('mhr.model_id', $user->getAuthIdentifier())
            ->where('p.name', 'platform.access-admin')
            ->whereIn("mhr.{$teamKey}", $scopeIds)
            ->distinct()
            ->pluck("mhr.{$teamKey}")
            ->map(strval(...))
            ->all());
    }

    /**
     * Whether the resolved user may open the console for `$brandId` — the
     * answer the console's own gate would give, asked from outside it (the
     * brand site's profile menu, #791). An operator user needs the
     * capability on an operator-scope role; a brand user needs it on a role
     * in that very brand. Resolves no team id and changes nothing: it is
     * meant for a scope instance that is not the request's console scope.
     */
    public function mayEnter(string $brandId): bool
    {
        if ($this->user === null || $this->operatorId === null) {
            return false;
        }

        if ($this->kind === self::KIND_OPERATOR) {
            return $this->operatorMayEnter ??= $this->scopesGrantingEntry($this->user, [$this->operatorId]) !== [];
        }

        return $this->kind === self::KIND_BRAND && in_array($brandId, $this->enterableBrandIds, true);
    }

    /**
     * Narrows a brand user's data reach to the one brand they work in —
     * called by `ResolveConsoleScope` after coercing the selection, before
     * the team id is pinned. Meaningless for an operator user.
     */
    public function activate(string $brandId): void
    {
        if ($this->kind !== self::KIND_BRAND) {
            return;
        }

        if (! in_array($brandId, $this->heldBrandIds, true)) {
            throw new LogicException('A brand user can only work inside a brand they hold a role on.');
        }

        $this->activeBrandId = $brandId;
        $this->brands = null;
    }

    public function activeBrandId(): ?string
    {
        return $this->activeBrandId;
    }

    /**
     * Every brand a brand user holds a role on. For coercion and the
     * selection bar only — never a data scope (#163 ruling).
     *
     * @return list<string>
     */
    public function heldBrandIds(): array
    {
        return $this->heldBrandIds;
    }

    /**
     * The held brands whose roles grant `platform.access-admin`: the only
     * ones a brand user may switch to or be coerced to.
     *
     * @return list<string>
     */
    public function enterableBrandIds(): array
    {
        return $this->enterableBrandIds;
    }

    /**
     * The selection bar's brands: for a brand user the enterable held
     * brands (a held brand without console entry would strand them on a
     * 403 with no way back), for an operator user every brand.
     *
     * @return list<array{id: string, name: string}>
     */
    public function heldBrandOptions(): array
    {
        if ($this->kind !== self::KIND_BRAND) {
            return $this->brandOptions();
        }

        if ($this->enterableBrandIds === []) {
            return [];
        }

        $options = [];

        foreach ($this->operatorBrandIds as $id) {
            if (in_array($id, $this->enterableBrandIds, true)) {
                $options[] = ['id' => $id, 'name' => $this->operatorBrandNames[$id]];
            }
        }

        return $options;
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
     * The brands this request may reach: every brand of the operator for an
     * operator user (and for a guest — the widest possible view), the one
     * active brand for a brand user (none before `activate()`).
     *
     * @return list<string>
     */
    public function brandIds(): array
    {
        if ($this->kind === self::KIND_BRAND) {
            return $this->activeBrandId === null ? [] : [$this->activeBrandId];
        }

        return ($this->kind === self::KIND_OPERATOR || $this->guest) ? $this->operatorBrandIds : [];
    }

    /** @return list<string> Every brand of the operator, whatever the user's reach. */
    public function operatorBrandIds(): array
    {
        return $this->operatorBrandIds;
    }

    public function allows(string $brandId): bool
    {
        return in_array($brandId, $this->brandIds(), true);
    }

    /**
     * Whether a row owned by `$brandId` is in reach: a brand's own row if the
     * brand is in scope, an operator-wide row (brand_id null) only for an
     * operator user (#370).
     */
    public function allowsRow(?string $brandId): bool
    {
        return $brandId === null ? $this->allBrandsAllowed() : $this->allows($brandId);
    }

    /**
     * @return Collection<int, Brand>
     */
    public function brands(): Collection
    {
        // A guest's brandIds() still hold the operator's brands (the query
        // hatch needs them), but there is nobody to show a picker to.
        if ($this->kind === null || $this->brandIds() === []) {
            return new Collection;
        }

        // Memoised: a console page asks for the picker, the name map and the
        // options in one request; resolve() and activate() reset it.
        return $this->brands ??= new Collection(array_values(array_map(
            fn (string $id): Brand => (new Brand)->newFromBuilder(['id' => $id, 'name' => $this->operatorBrandNames[$id]]),
            array_filter($this->operatorBrandIds, fn (string $id): bool => in_array($id, $this->brandIds(), true)),
        )));
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    public function brandOptions(): array
    {
        return array_values($this->brands()
            ->map(fn (Brand $brand): array => ['id' => (string) $brand->getKey(), 'name' => $brand->name])
            ->all());
    }

    /**
     * @return array<string, string>
     */
    public function brandNames(): array
    {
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
