<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Middleware;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Konventix\Platform\Operators\ConsoleEventSources;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelection;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;

/**
 * D-SEL-04: opening an event-addressed page (`/admin/events/{event}/…`)
 * directly sets the console selection to that event and its brand, so the
 * bar never says one event while the page shows another. Runs after
 * `ResolveConsoleScope`: it needs the scope to know which events the user
 * may open, and it never selects one they may not. JSON requests (polling
 * from a stale tab) pass through untouched.
 */
class SyncSelectionFromEventRoute
{
    public function __construct(
        private readonly ConsoleScope $scope,
        private readonly ConsoleSelection $selection,
        private readonly ConsoleEventSources $sources,
        private readonly PermissionRegistrar $permissions,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $parameter = $request->route()?->parameter('event');
        $eventId = $parameter instanceof Model ? (string) $parameter->getKey() : $parameter;

        if (
            $request->isMethod('GET')
            && ! $request->expectsJson()
            && is_string($eventId)
            && $this->scope->isResolved()
            && $this->selection->eventId() !== $eventId
        ) {
            $this->sync($request, $eventId);
        }

        return $next($request);
    }

    private function sync(Request $request, string $eventId): void
    {
        // The brands the user may switch to: every brand of the operator for
        // an operator user, the enterable held brands for a brand user
        // (`allows()` alone is the active brand, which is not the question).
        $switchable = $this->scope->allBrandsAllowed() ? $this->scope->brandIds() : $this->scope->enterableBrandIds();

        $known = collect($this->sources->eventsFor(null))->firstWhere('id', $eventId);

        // A brand user's hatch reaches the active brand only, so an event of
        // another held brand is looked up under that brand's own name.
        if ($known === null && ! $this->scope->allBrandsAllowed()) {
            foreach ($switchable as $brandId) {
                $candidate = collect($this->sources->eventsFor($brandId))->firstWhere('id', $eventId);

                if ($candidate !== null && $candidate['brandId'] === $brandId) {
                    $known = $candidate;

                    break;
                }
            }
        }

        if ($known === null || ! in_array($known['brandId'], $switchable, true)) {
            return;
        }

        if (! $this->scope->allBrandsAllowed() && $this->scope->activeBrandId() !== $known['brandId']) {
            // Mirrors ResolveConsoleScope: the brand switched to becomes the
            // active one and the permission team follows it.
            $this->scope->activate($known['brandId']);
            $this->permissions->setPermissionsTeamId($known['brandId']);
            $request->user()?->unsetRelation('roles');
            $request->user()?->unsetRelation('permissions');
        }

        $this->selection->select($known['brandId'], $eventId);
    }
}
