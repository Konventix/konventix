<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Broadcasting;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Models\EventSummary;
use Konventix\Competition\Providers\CompetitionServiceProvider;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * Who may listen to an event's board (board design §6, §9.2): a console
 * user holding `ViewCompetitions` whose console scope includes the event's
 * brand, with `competition` on for it — the same three checks the page
 * makes. Resolved at call time; nothing is kept on `$this`.
 *
 * Dormant since ruling P6 (dated 2026-09-29, final review I1): nothing
 * broadcasts on this channel any more (`RefreshBoard` no longer dispatches
 * `CompetitionBoardChanged`), and it could not authorise on the admin host
 * regardless, for lack of an `/admin/broadcasting/auth` route. Kept for the
 * follow-up issue that gives the console its own operator-level Reverb
 * application.
 */
final class BoardChannel
{
    public const string PATTERN = 'competition-board.{eventId}';

    public static function nameFor(string $eventId): string
    {
        return 'competition-board.'.$eventId;
    }

    public function join(Authenticatable $user, string $eventId): bool
    {
        if (! Gate::forUser($user)->allows(Permission::ViewCompetitions->value)) {
            return false;
        }

        $brandId = EventSummary::withoutBrandScope()->where('event_id', $eventId)->value('brand_id');

        if (! is_string($brandId)) {
            return false;
        }

        if (! app(ModuleGate::class)->isActiveForBrand(CompetitionServiceProvider::moduleName(), $brandId)) {
            return false;
        }

        return in_array($brandId, app(ConsoleScope::class)->brandIds(), true);
    }
}
