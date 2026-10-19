<?php

declare(strict_types=1);

namespace Konventix\Competition\Desk\Broadcasting;

use Illuminate\Contracts\Auth\Authenticatable;
use Konventix\Competition\Desk\DeskPowers;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Providers\CompetitionServiceProvider;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * Who may listen to a competition's desk inbox (spec A7.2): a console user
 * holding `competition.record-results` or `community.moderate-community`
 * (Community's capability, named by string — this module imports nothing of
 * Community's), whose console scope includes the competition's brand, with
 * `competition` on for it. A brand-scoped user of one brand therefore never
 * hears another brand's desk, whatever they hold. Joined through
 * `POST /admin/broadcasting/auth` and registered on the operator console's
 * Reverb connection only, like `BoardChannel` (#374): the inbox is a console
 * page. Resolved at call time; nothing is kept on `$this`.
 */
final class DeskChannel
{
    public const string PATTERN = 'competition-desk.{competitionId}';

    public static function nameFor(string $competitionId): string
    {
        return 'competition-desk.'.$competitionId;
    }

    public function join(Authenticatable $user, string $competitionId): bool
    {
        // The inbox page's own rule (`DeskPowers`, ADR-0015 step 4 R25).
        if (! DeskPowers::of(Actor::fromPrincipal($user))->opensChatInbox()) {
            return false;
        }

        $brandId = Competition::withoutBrandScope()->whereKey($competitionId)->value('brand_id');

        if (! is_string($brandId)) {
            return false;
        }

        if (! app(ModuleGate::class)->isActiveForBrand(CompetitionServiceProvider::moduleName(), $brandId)) {
            return false;
        }

        return in_array($brandId, app(ConsoleScope::class)->brandIds(), true);
    }
}
