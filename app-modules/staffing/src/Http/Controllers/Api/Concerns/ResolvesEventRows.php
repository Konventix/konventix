<?php

declare(strict_types=1);

namespace Konventix\Staffing\Http\Controllers\Api\Concerns;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Staffing\Models\EventSummary;
use Konventix\Staffing\Providers\StaffingServiceProvider;
use Konventix\Staffing\Queries\EventShiftsQuery;
use Konventix\Staffing\Roster\EventRows;

/**
 * What the token API's Staffing controllers share, and only lookups: the
 * brand of the path (`ResolveApiBrand`), the module gate, the event and the
 * rows below it through the same finders as the console (`EventRows`), and
 * who the audit entry should name.
 *
 * A row outside the brand or the event answers 404, a brand with Staffing
 * off 403 (the write Actions refuse it alike). The capability checks are the
 * finder Queries' and the Actions', never this trait's (ADR-0073).
 */
trait ResolvesEventRows
{
    private function brand(Request $request): Brand
    {
        /** @var Brand $brand */
        $brand = $request->attributes->get('brand');

        // Reads honour the module gate like the writes (which the Actions refuse with a 403).
        abort_unless(app(ModuleGate::class)->isActiveForBrand(StaffingServiceProvider::moduleName(), (string) $brand->getKey()), 403);

        return $brand;
    }

    private function summary(Request $request, ActionDispatcher $dispatcher, string $event): EventSummary
    {
        return (new EventRows($dispatcher))->event([(string) $this->brand($request)->getKey()], $event);
    }

    /**
     * The user to record on an Action that names its lead (`assigned_by_user_id`,
     * the audit entry), or null for a caller that is not a user: an API token
     * is its own actor, and the audit trail names it from the ambient actor.
     */
    private function actorUserId(): ?string
    {
        $actor = Actor::fromPrincipal(Auth::user() ?? abort(401));

        return $actor->type === ActorType::User ? $actor->id : null;
    }

    /**
     * The `team` and `state` filters of a shift list, validated.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private function shiftFilters(Request $request): array
    {
        $filters = $request->validate([
            'team' => ['nullable', 'ulid'],
            'state' => ['nullable', Rule::in(EventShiftsQuery::STATES)],
        ]);

        return [$filters['team'] ?? null, $filters['state'] ?? null];
    }
}
