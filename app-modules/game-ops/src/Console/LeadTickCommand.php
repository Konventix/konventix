<?php

declare(strict_types=1);

namespace Konventix\GameOps\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Konventix\GameOps\Actions\AcquireServer;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Enums\Provisioning;
use Konventix\GameOps\Models\GameMode;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Providers\GameOpsServiceProvider;
use Konventix\GameOps\Servers\ServerPoolBusy;
use Konventix\GameOps\Sessions\IllegalSessionTransition;
use Konventix\GameOps\Sessions\LeadFloor;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;
use Throwable;

/**
 * Starts servers a few minutes before their match (spec §6.2, D-GOP-09):
 * every `waiting` session whose `scheduled_at − mode.lead_minutes` has
 * passed (a mode that names no lead uses `game-ops.default_lead_minutes`; a
 * mode without provisioning is never started). A catalogue mode with no free
 * server leaves its session waiting and is asked again every minute, which
 * is the queue (A5, #783). A lease's TTL counts from allocation, so earlier would burn lease
 * time and block servers. Gated per session brand (the scheduler has no
 * brand); each Action runs in its brand's context; one session's failure
 * never stops the rest. Every minute, `withoutOverlapping(10)`. A session
 * scheduled more than `lead_floor_minutes` ago and not announced since is
 * left alone (`Sessions\LeadFloor`, #424, C4): a late round announced just
 * now with its old time is leased; `0` switches the floor off.
 */
final class LeadTickCommand extends Command
{
    protected $signature = 'game-ops:tick';

    protected $description = 'Lease a game server for every match whose lead time has come.';

    public function handle(ActionDispatcher $dispatcher, ModuleGate $gate, BrandContext $brands): int
    {
        $now = CarbonImmutable::now();
        $system = $dispatcher->as(Actor::system('game-ops:lead-tick'));

        /** @var array<string, bool> $active */
        $active = [];
        $started = 0;
        $waiting = 0;

        $floor = LeadFloor::cutoff($now);

        $due = MatchSession::withoutBrandScope()
            ->select('game_ops_match_sessions.*')
            ->join('game_ops_game_modes', 'game_ops_game_modes.id', '=', 'game_ops_match_sessions.game_mode_id')
            ->where('game_ops_match_sessions.state', MatchSessionState::Waiting)
            // A mode without provisioning gets no server and no session (A5).
            ->where('game_ops_game_modes.provisioning', '!=', Provisioning::None->value)
            ->whereRaw("game_ops_match_sessions.scheduled_at - (coalesce(game_ops_game_modes.lead_minutes, ?) * interval '1 minute') <= ?", [GameMode::defaultLeadMinutes(), $now])
            ->when($floor !== null, fn ($query) => $query->where(fn ($recent) => $recent
                ->where('game_ops_match_sessions.scheduled_at', '>=', $floor)
                ->orWhere('game_ops_match_sessions.updated_at', '>=', $floor)))
            ->orderBy('game_ops_match_sessions.scheduled_at')
            ->get();

        foreach ($due as $session) {
            try {
                if (! ($active[$session->brand_id] ??= $gate->isActiveForBrand(GameOpsServiceProvider::moduleName(), $session->brand_id))) {
                    continue;
                }

                $brand = Brand::query()->findOrFail($session->brand_id);
                $brands->withBrand($brand, fn (): mixed => $system->dispatch(AcquireServer::class, $session));
                $started++;
            } catch (IllegalSessionTransition) {
                // Moved on under the lock (the desk was faster).
            } catch (ServerPoolBusy) {
                // Every catalogue server is taken: the match keeps waiting and
                // is asked again next minute, oldest first (A5, #783).
                $waiting++;
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        $this->info("Started {$started} server request(s)".($waiting > 0 ? ", {$waiting} waiting for a free catalogue server" : '').'.');

        return self::SUCCESS;
    }
}
