<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Competition\Board\CompetitionTimeline;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Events\CompetitionEndProjected;
use Konventix\Competition\Models\Competition;

/**
 * Tells the outside a competition's projected end (board design §8.3). The
 * threshold is checked against `projected_ends_at_announced` — what was last
 * told — never against the previous computation. A plan or pause write
 * announces any change; the tick (`$onlyOnDrift`) only a move of more than
 * 15 minutes. Drafts, finished and cancelled competitions tell nobody.
 */
final class AnnounceProjectedEnd
{
    public const int DRIFT_MINUTES = 15;

    public function __construct(
        private readonly CompetitionTimeline $timeline,
    ) {}

    public function handle(Competition $competition, bool $onlyOnDrift = false): bool
    {
        if (in_array($competition->status, [
            CompetitionStatus::Draft, CompetitionStatus::Finished, CompetitionStatus::Cancelled,
        ], true)) {
            return false;
        }

        $result = $this->timeline->for($competition);
        $end = $result->projectedEndsAt;

        // Neither the competition nor its event has a start: the timeline
        // is right to project from now, but that end moves every time this
        // runs and is not something to tell Agenda (final review, I3).
        if ($end === null || $result->anchoredAtNow) {
            return false;
        }

        // A cheap check outside the lock: most calls find nothing has moved
        // and never need to take it. The transaction below re-reads under
        // `lockForUpdate()` and compares again, so two concurrent writers
        // cannot both pass this and both emit (final review, part 3, M2).
        $last = $competition->projected_ends_at_announced;

        $moved = match (true) {
            $last === null => true,
            $onlyOnDrift => abs($end->getTimestamp() - $last->getTimestamp()) > self::DRIFT_MINUTES * 60,
            default => $end->getTimestamp() !== $last->getTimestamp(),
        };

        if (! $moved) {
            return false;
        }

        return DB::transaction(function () use ($competition, $result, $end, $onlyOnDrift): bool {
            /** @var Competition $locked */
            $locked = Competition::withoutBrandScope()->where('brand_id', $competition->brand_id)->whereKey($competition->getKey())->lockForUpdate()->firstOrFail();

            $last = $locked->projected_ends_at_announced;

            $moved = match (true) {
                $last === null => true,
                $onlyOnDrift => abs($end->getTimestamp() - $last->getTimestamp()) > self::DRIFT_MINUTES * 60,
                default => $end->getTimestamp() !== $last->getTimestamp(),
            };

            if (! $moved) {
                return false;
            }

            $locked->forceFill(['projected_ends_at_announced' => $end])->save();

            $announced = new CompetitionEndProjected(
                competitionId: (string) $competition->getKey(),
                eventId: $competition->event_id,
                brandId: $competition->brand_id,
                plannedEndsAt: $result->plannedEndsAt?->toIso8601String(),
                projectedEndsAt: $end->toIso8601String(),
                at: now()->toIso8601String(),
            );

            DB::afterCommit(static function () use ($announced): void {
                event($announced);
            });

            return true;
        });
    }

    public function forEvent(string $brandId, string $eventId, bool $onlyOnDrift = false): int
    {
        $announced = 0;

        foreach (Competition::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->whereNotIn('status', [CompetitionStatus::Draft->value, CompetitionStatus::Finished->value, CompetitionStatus::Cancelled->value])
            ->get() as $competition) {
            if ($this->handle($competition, $onlyOnDrift)) {
                $announced++;
            }
        }

        return $announced;
    }
}
