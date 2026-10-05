<?php

declare(strict_types=1);

namespace Konventix\GameOps\Providers;

use Konventix\GameOps\Console\AnnounceCatalogueCommand;
use Konventix\GameOps\Enums\Permission;
use Konventix\Platform\Modules\ModuleServiceProvider;
use Konventix\Platform\Permissions\DefaultRole;

/**
 * Registers everything this module owns. Registration is unconditional and
 * happens at boot; whether the module is *active* is a per-brand Pennant gate
 * applied at four points — routes, navigation, UI slots, listeners (ADR-0003).
 *
 * Never move any of this wiring into a central provider.
 */
class GameOpsServiceProvider extends ModuleServiceProvider
{
    /**
     * The module's Pennant feature name and route-middleware key.
     */
    public static function moduleName(): string
    {
        return 'game-ops';
    }

    /**
     * The base provider's wiring, then the module's own commands: the
     * catalogue backfill (design §9.1).
     */
    public function boot(): void
    {
        parent::boot();

        $this->commands([
            AnnounceCatalogueCommand::class,
        ]);
    }

    /**
     * One starting role (design §10): the people who run the servers during
     * an event need every GameOps capability, and a brand that wants to keep
     * connections to fewer hands builds a narrower role from the same enum.
     * Materialised on activation and by `permissions:sync` (ADR-0045).
     *
     * @return list<DefaultRole>
     */
    public function defaultRoles(): array
    {
        return [
            DefaultRole::of('game-ops.operator', 'GameOps Operator', ...Permission::cases()),
        ];
    }
}
