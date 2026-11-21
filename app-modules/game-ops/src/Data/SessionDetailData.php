<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Carbon\CarbonImmutable;
use Konventix\GameOps\Matches\HandlerReportKind;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Models\PlayerGameAccount;
use Konventix\GameOps\Sessions\LeadFloor;
use Konventix\GameOps\Status\ServerStatusStore;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The desk's session page (spec §11): the snapshot, Steam coverage per
 * side, the timeline, what the handler reported and every server the
 * session used. The result is read from the keys `RecordHandlerReport`
 * stores (`scores`, `maps`, `late_reports`); anything else in it stays on
 * the server. `serverEndsAt` is when the server in hand runs out;
 * `serverTimeCapped` says its lease already is as long as the template
 * allows, so no renewal can add more (spec §6.6). `tooLateForAutomaticStart`:
 * a waiting session past the lead floor, which the tick no longer leases
 * (#424). `lateResults` are the scores of the `match_end` reports that came
 * after the session had stopped being live (a failed session's lost match,
 * RUN-05): parked, never recorded, shown so the desk can enter them by hand.
 */
#[TypeScript]
final class SessionDetailData extends Data
{
    /**
     * @param  list<string>  $mapPool
     * @param  list<SessionSideData>  $sides
     * @param  array<string, int>  $scores
     * @param  list<array{name: string, scores: array<string, int>}>  $maps
     * @param  list<array{scores: array<string, int>, winnerEntrantId: string|null, occurredAt: string}>  $lateResults
     * @param  list<DeploymentRowData>  $deployments
     */
    public function __construct(
        public readonly string $id,
        public readonly string $brandId,
        public readonly string $label,
        public readonly string $gameLabel,
        public readonly ?string $eventName,
        public readonly ?string $scheduledAt,
        public readonly string $state,
        public readonly ?string $failureReason,
        public readonly ?string $failureDetail,
        public readonly int $attempt,
        public readonly int $bestOf,
        public readonly array $mapPool,
        public readonly array $sides,
        public readonly ?string $unhealthySince,
        public readonly ?string $lastHandlerSeenAt,
        public readonly ?string $liveAt,
        public readonly ?string $endedAt,
        public readonly array $scores,
        public readonly array $maps,
        public readonly int $lateReports,
        public readonly array $lateResults,
        public readonly array $deployments,
        public readonly ?string $serverEndsAt,
        public readonly bool $serverTimeCapped,
        public readonly bool $tooLateForAutomaticStart,
        /** #818: the tournament desk at this session's match (`SessionRowData::deskUrlOf()`). */
        public readonly ?string $deskUrl = null,
    ) {}

    public static function ofSession(MatchSession $session, ?string $eventName, ?Deployment $current, bool $serverTimeCapped): self
    {
        $members = $session->memberUserIds();
        $linked = PlayerGameAccount::linkedUserIds($members);
        $result = $session->result ?? [];
        // One cache read for every server the session used; only one holds a
        // server at a time, and the others read unknown once their entry expires.
        $statuses = app(ServerStatusStore::class)->many(array_values($session->deployments->map(static fn (Deployment $deployment): string => 'deployment:'.$deployment->getKey())->all()));

        return new self(
            id: (string) $session->getKey(),
            brandId: (string) $session->brand_id,
            label: SessionRowData::labelOf($session),
            gameLabel: SessionRowData::gameLabelOf($session),
            eventName: $eventName,
            scheduledAt: $session->scheduled_at->toIso8601String(),
            state: $session->state->value,
            failureReason: $session->failure_reason?->value,
            failureDetail: $session->failure_detail,
            attempt: (int) $session->attempt,
            bestOf: (int) $session->best_of,
            mapPool: $session->map_pool,
            sides: array_map(
                static fn (array $side): SessionSideData => new SessionSideData(
                    entrantId: $side['entrant_id'],
                    name: $side['name'],
                    members: count($side['member_user_ids']),
                    linked: count(array_intersect($side['member_user_ids'], $linked)),
                ),
                $session->sides,
            ),
            unhealthySince: $session->unhealthy_since?->toIso8601String(),
            lastHandlerSeenAt: $session->last_handler_seen_at?->toIso8601String(),
            liveAt: $session->live_at?->toIso8601String(),
            endedAt: $session->ended_at?->toIso8601String(),
            scores: array_map(intval(...), (array) ($result['scores'] ?? [])),
            maps: array_map(
                static fn (array $map): array => [
                    'name' => $map['name'],
                    'scores' => array_map(intval(...), $map['scores']),
                ],
                $result['maps'] ?? [],
            ),
            lateReports: count((array) ($result['late_reports'] ?? [])),
            lateResults: self::lateResultsOf((array) ($result['late_reports'] ?? [])),
            deployments: array_values($session->deployments
                ->map(static fn (Deployment $deployment): DeploymentRowData => DeploymentRowData::ofModel($deployment, $statuses['deployment:'.$deployment->getKey()] ?? null))
                ->all()),
            serverEndsAt: $current !== null && $current->state->holdsServer() ? $current->expires_at?->toIso8601String() : null,
            serverTimeCapped: $serverTimeCapped,
            tooLateForAutomaticStart: LeadFloor::passed($session),
            deskUrl: SessionRowData::deskUrlOf($session),
        );
    }

    /**
     * The parked `match_end` reports (`HandlerReport::toArray()` shape), in
     * the order they arrived.
     *
     * @param  array<array-key, mixed>  $reports
     * @return list<array{scores: array<string, int>, winnerEntrantId: string|null, occurredAt: string}>
     */
    private static function lateResultsOf(array $reports): array
    {
        $results = [];

        foreach ($reports as $report) {
            if (! is_array($report) || ($report['kind'] ?? null) !== HandlerReportKind::MatchEnd->value) {
                continue;
            }

            $winner = $report['winnerEntrantId'] ?? null;
            $results[] = [
                'scores' => array_map(intval(...), (array) ($report['scores'] ?? [])),
                'winnerEntrantId' => is_string($winner) ? $winner : null,
                'occurredAt' => CarbonImmutable::parse((string) ($report['occurredAt'] ?? 'now'))->toIso8601String(),
            ];
        }

        return $results;
    }
}
