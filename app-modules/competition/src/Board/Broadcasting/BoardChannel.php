<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Broadcasting;

use Illuminate\Contracts\Auth\Authenticatable;
use Konventix\Competition\Models\EventSummary;
use Konventix\Competition\Providers\CompetitionServiceProvider;
use Konventix\Competition\Queries\CompetitionsAdminQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * Who may listen to an event's board (board design §6, §9.2): a console
 * user holding `ViewCompetitions` whose console scope includes the event's
 * brand, with `competition` on for it — the same three checks the page
 * makes. Resolved at call time; nothing is kept on `$this`.
 *
 * Joined through the console's own `POST /admin/broadcasting/auth` (#374),
 * where `ResolveConsoleScope` has already run, and registered on the
 * operator console's Reverb connection only (`routes/channels.php`).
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
        // The board page's own Query, asked as the joining user (umbrella §4.3).
        if (! app(ActionDispatcher::class)->as(Actor::fromPrincipal($user))->canQuery(CompetitionsAdminQuery::class)) {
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
