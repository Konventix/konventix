<?php

declare(strict_types=1);

namespace Konventix\GameOps\Http\Controllers\Admin\Concerns;

use Illuminate\Database\Eloquent\Model;
use Konventix\GameOps\Providers\GameOpsServiceProvider;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Modules\ModuleInactiveInConsole;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * Keeps GameOps' console to the brands this console user may see that run
 * GameOps (ADR-0029, #163, #420). A copy of Sponsoring's concern of the same
 * name, not an import (ADR-0004), without its row finders: GameOps
 * controllers load rows only through Queries (D-GOP-15) and hand the row
 * here.
 *
 * It is also the console's module gate (ADR-0003): the admin host resolves
 * no brand, so `ensure-module:game-ops` cannot be route middleware. A brand
 * with the module off counts as a stranger's — except that a brand the user
 * may see answers the "module not enabled" page instead of a bare 404.
 *
 * Asked afresh on every call and never kept on `$this`: a controller can
 * outlive its request under Octane.
 */
trait ScopesToOperator
{
    /**
     * The brands this console user may see that have `game-ops` on.
     *
     * @return list<string>
     */
    private function operatorBrandIds(): array
    {
        $gate = app(ModuleGate::class);

        return array_values(array_filter(
            app(ConsoleScope::class)->brandIds(),
            static fn (string $brandId): bool => $gate->isActiveForBrand(GameOpsServiceProvider::moduleName(), $brandId),
        ));
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    private function operatorBrandOptions(): array
    {
        $ids = $this->operatorBrandIds();

        return array_values(array_filter(
            app(ConsoleScope::class)->brandOptions(),
            static fn (array $option): bool => in_array($option['id'], $ids, true),
        ));
    }

    /**
     * A row a Query returned, held to the scope and the module gate. The
     * row's `brand_id` is read raw: strict models throw on a missing
     * attribute.
     */
    private function ensureOperatorOwns(Model $row): void
    {
        $this->ensureOperatorOwnsBrand((string) ($row->getAttributes()['brand_id'] ?? ''));
    }

    /**
     * The same rule for a brand the request names (a create form's
     * `brand_id`, a connection's `{brand}`): 404 outside the scope, the
     * "module not enabled" page for a visible brand with GameOps off.
     */
    private function ensureOperatorOwnsBrand(string $brandId): void
    {
        if (in_array($brandId, $this->operatorBrandIds(), true)) {
            return;
        }

        throw_if($brandId !== '' && app(ConsoleScope::class)->allows($brandId), new ModuleInactiveInConsole(GameOpsServiceProvider::moduleName()));

        abort(404);
    }
}
