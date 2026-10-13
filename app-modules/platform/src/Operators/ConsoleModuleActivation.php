<?php

declare(strict_types=1);

namespace Konventix\Platform\Operators;

use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Modules\RequestBrandLookup;

/**
 * "Is module X switched on for what this console request works on?" (#420).
 *
 * The admin host resolves no brand (ADR-0029), so `ModuleGate::isActive()`
 * reads every gateable module as off there. The console's answer is the
 * selection's brand when one is picked (and in scope), otherwise any brand
 * of the console scope — asked per brand through
 * `ModuleGate::isActiveForBrand()`, which never touches the ambient brand.
 *
 * Bound `scoped`: it memoises per request (the console navigation asks for
 * every admin entry on every page), and under Octane a singleton would carry
 * one request's scope and answers into the next.
 */
final class ConsoleModuleActivation
{
    /** @var array<string, bool> */
    private array $active = [];

    public function __construct(
        private readonly ModuleGate $gate,
        private readonly ConsoleScope $scope,
        private readonly ConsoleSelection $selection,
    ) {}

    public function isActive(string $module): bool
    {
        if (! $this->gate->isGateable($module)) {
            return true;
        }

        if (array_key_exists($module, $this->active)) {
            return $this->active[$module];
        }

        $selected = $this->selectedBrandId();
        $brandIds = $selected === null ? $this->scope->brandIds() : [$selected];
        app(RequestBrandLookup::class)->preload($brandIds);
        $active = false;

        foreach ($brandIds as $brandId) {
            if ($this->gate->isActiveForBrand($module, $brandId)) {
                $active = true;

                break;
            }
        }

        return $this->active[$module] = $active;
    }

    /**
     * The console selection's brand, if this console user may see it.
     */
    public function selectedBrandId(): ?string
    {
        $selected = $this->selection->brandId();

        return $selected !== null && $this->scope->allows($selected) ? $selected : null;
    }
}
