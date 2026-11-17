<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Konventix\GameOps\Enums\DeploymentProvider;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Jobs\ConfigureMatch;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Sessions\SessionTransitions;

/**
 * Claims a free server from the brand's own catalogue for a match (A5, #783,
 * D-GOP-29): the pool #760 built, with its busy tracking. A server is free
 * while no deployment that is not terminal holds it
 * (`StaticServerUsage`, backed by the partial unique index
 * `game_ops_deployments_static_server_busy`); a claim is that deployment,
 * so a second match asking at the same moment cannot take it.
 *
 * Which servers count (D-GOP-37): the ones the desk picker would offer for
 * the match (`CatalogueServers::offered()`), and of those only servers that
 * are assigned to the match's event or to no event at all, so another
 * event's servers are never taken; the ones assigned to this match's event
 * come first, then by name. The same secrets are copied onto the deployment
 * as when the desk picks a server, and wiped when it ends.
 *
 * The claim is made inside `AcquireServer`'s transaction, never by a queued
 * job: a free server is a database fact, so the match is configured within
 * the same minute the lead tick asks. With none free the transaction rolls
 * back (`ServerPoolBusy`) and the session stays `waiting`; the lead tick
 * asks again every minute, oldest match first, which is the queue.
 *
 * What a held server is after that (credentials from the row, nothing to
 * give back) is `ManualServerProvider`'s.
 */
final class CatalogueServerProvider extends ManualServerProvider
{
    public function kind(): DeploymentProvider
    {
        return DeploymentProvider::Catalogue;
    }

    public function request(MatchSession $session, Deployment $deployment): void
    {
        $server = $this->claimable($session);

        if ($server === null) {
            throw ServerPoolBusy::forMatch();
        }

        $deployment->forceFill([
            'state' => DeploymentState::Ready,
            ...CatalogueServers::endpoint($server),
        ])->save();

        SessionTransitions::move($session, MatchSessionState::Configuring);
        $session->save();

        ConfigureMatch::dispatch($session->id)->afterCommit();
    }

    /**
     * The first free server, locked (a concurrent claim skips a row that is
     * being claimed: it takes another or waits for the next tick).
     */
    private function claimable(MatchSession $session): ?StaticServer
    {
        $eventId = (string) $session->event_id;
        $assigned = static fn (): QueryBuilder => DB::table('game_ops_static_server_events as assigned')
            ->whereColumn('assigned.static_server_id', 'game_ops_static_servers.id');

        $candidates = CatalogueServers::offered($session)
            ->where('game_ops_static_servers.has_rcon_password', true)
            ->where(fn (Builder $query) => $query
                ->whereNotExists($assigned())
                ->orWhereExists($assigned()->where('assigned.event_id', $eventId)))
            ->orderByRaw(
                'exists (select 1 from game_ops_static_server_events as assigned where assigned.static_server_id = game_ops_static_servers.id and assigned.event_id = ?) desc',
                [$eventId],
            )
            ->orderBy('game_ops_static_servers.name')
            ->orderBy('game_ops_static_servers.id')
            ->lock('for update skip locked')
            ->get();

        foreach ($candidates as $server) {
            if (StaticServerUsage::busyDeployment((string) $server->getKey(), (string) $session->getKey()) === null) {
                return $server;
            }
        }

        return null;
    }
}
