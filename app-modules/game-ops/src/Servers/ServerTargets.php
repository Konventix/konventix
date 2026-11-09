<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\ServerKind;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\EventSummary;
use Konventix\GameOps\Models\StaticServer;
use Throwable;

/**
 * What the status poller probes this round (D-GOP-20, #760); asked by
 * `gop-status`'s job every round, so it is cheap and reads no secret.
 *
 *  - catalogue servers that are enabled and assigned to an event that is
 *    running or starts within `LEAD_HOURS`: visible to players or not, since
 *    the console shows status for all of them;
 *  - deployments in a live state (`ready`, `in_use`) with a host and a port,
 *    always CS2 (a Spawnpoint or manual match server).
 *
 * A manual deployment copied from a catalogue server is the same socket as
 * that server: it is probed once, as the catalogue entry (listed first).
 * Brand-agnostic on purpose: the scheduler has no brand, and a module that is
 * off for a brand never has a deployment or an assigned server worth probing
 * (the console that assigns them is gated).
 */
final class ServerTargets
{
    /** A server is probed from this long before its event starts. */
    public const int LEAD_HOURS = 24;

    /**
     * @return list<ProbeTarget>
     */
    public function current(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $targets = [];

        foreach ($this->staticServers($now) as $target) {
            $targets[$target->addressKey()] = $target;
        }

        foreach ($this->deployments() as $target) {
            $targets[$target->addressKey()] ??= $target;
        }

        return array_values($targets);
    }

    /**
     * @return list<ProbeTarget>
     */
    private function staticServers(CarbonImmutable $now): array
    {
        $eventIds = $this->activeEventIds($now);

        if ($eventIds === []) {
            return [];
        }

        $targets = [];

        $servers = StaticServer::withoutBrandScope()
            ->where('is_enabled', true)
            ->whereIn('id', DB::table('game_ops_static_server_events')->whereIn('event_id', $eventIds)->select('static_server_id'))
            ->orderBy('id')
            ->get(['id', 'kind', 'host', 'port']);

        foreach ($servers as $server) {
            $targets[] = new ProbeTarget($server->kind, $server->host, $server->port, ProbeTarget::STATIC, (string) $server->getKey());
        }

        return $targets;
    }

    /**
     * @return list<ProbeTarget>
     */
    private function deployments(): array
    {
        $targets = [];

        $deployments = Deployment::withoutBrandScope()
            ->whereIn('state', [DeploymentState::Ready->value, DeploymentState::InUse->value])
            ->whereNotNull('host')
            ->whereNotNull('port')
            ->orderBy('id')
            ->get(['id', 'host', 'port']);

        foreach ($deployments as $deployment) {
            $targets[] = new ProbeTarget(ServerKind::Cs2, (string) $deployment->host, (int) $deployment->port, ProbeTarget::DEPLOYMENT, (string) $deployment->getKey());
        }

        return $targets;
    }

    /**
     * The assigned events that are running or about to start. The start is
     * wall-clock on the event's own zone (ADR-0027); an event whose start
     * was never heard counts only while it is running, and a published one
     * whose end has passed does not count.
     *
     * @return list<string>
     */
    private function activeEventIds(CarbonImmutable $now): array
    {
        $summaries = EventSummary::withoutBrandScope()
            ->whereIn('event_id', DB::table('game_ops_static_server_events')->select('event_id'))
            ->whereIn('state', ['published', 'running'])
            ->get(['event_id', 'state', 'timezone', 'starts_at', 'ends_at']);

        $ids = [];

        foreach ($summaries as $summary) {
            if ($summary->state === 'running' || $this->startsWithinLead($summary, $now)) {
                $ids[] = $summary->event_id;
            }
        }

        return $ids;
    }

    private function startsWithinLead(EventSummary $summary, CarbonImmutable $now): bool
    {
        if ($summary->starts_at === null) {
            return false;
        }

        try {
            $start = CarbonImmutable::parse($summary->starts_at, $summary->timezone ?? 'UTC');
        } catch (Throwable) {
            return false;
        }

        if ($summary->ends_at !== null && CarbonImmutable::parse($summary->ends_at, $summary->timezone ?? 'UTC')->lessThan($now)) {
            return false;
        }

        return $start->lessThanOrEqualTo($now->addHours(self::LEAD_HOURS));
    }
}
