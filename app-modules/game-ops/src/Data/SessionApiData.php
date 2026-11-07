<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\MatchSession;
use Spatie\LaravelData\Data;

/**
 * One session through the token API (#751): the console's session page
 * (`SessionDetailData`, which does the reading of the snapshot and the
 * handler's result) plus `actions`, the buttons the caller may press now.
 *
 * What is left out on purpose: the failure detail of the session and of its
 * deployments, because they carry the provider's and the handler's own words
 * (`failureReason` is the enum and says what went wrong), and any password
 * (a manual server says only whether one is set).
 */
final class SessionApiData extends Data
{
    /**
     * @param  list<string>  $mapPool
     * @param  list<SessionSideData>  $sides
     * @param  array<string, int>  $scores
     * @param  list<array{name: string, scores: array<string, int>}>  $maps
     * @param  list<DeploymentApiData>  $deployments
     */
    public function __construct(
        public readonly string $id,
        public readonly string $brandId,
        public readonly string $eventId,
        public readonly string $label,
        public readonly string $gameLabel,
        public readonly string $scheduledAt,
        public readonly string $state,
        public readonly ?string $failureReason,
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
        public readonly array $deployments,
        public readonly ?string $serverEndsAt,
        public readonly bool $serverTimeCapped,
        public readonly bool $tooLateForAutomaticStart,
        public readonly SessionActionsData $actions,
    ) {}

    /**
     * @param  array{start: bool, retry: bool, manualServer: bool, configureAnyway: bool, release: bool, abandon: bool}  $can
     */
    public static function ofSession(MatchSession $session, ?Deployment $current, bool $serverTimeCapped, array $can): self
    {
        $detail = SessionDetailData::ofSession($session, null, $current, $serverTimeCapped);

        return new self(
            id: $detail->id,
            brandId: $detail->brandId,
            eventId: (string) $session->event_id,
            label: $detail->label,
            gameLabel: $detail->gameLabel,
            scheduledAt: (string) $detail->scheduledAt,
            state: $detail->state,
            failureReason: $detail->failureReason,
            attempt: $detail->attempt,
            bestOf: $detail->bestOf,
            mapPool: $detail->mapPool,
            sides: $detail->sides,
            unhealthySince: $detail->unhealthySince,
            lastHandlerSeenAt: $detail->lastHandlerSeenAt,
            liveAt: $detail->liveAt,
            endedAt: $detail->endedAt,
            scores: $detail->scores,
            maps: $detail->maps,
            lateReports: $detail->lateReports,
            deployments: array_values($session->deployments->map(static fn (Deployment $deployment): DeploymentApiData => DeploymentApiData::ofModel($deployment))->all()),
            serverEndsAt: $detail->serverEndsAt,
            serverTimeCapped: $detail->serverTimeCapped,
            tooLateForAutomaticStart: $detail->tooLateForAutomaticStart,
            actions: SessionActionsData::of($can),
        );
    }
}
