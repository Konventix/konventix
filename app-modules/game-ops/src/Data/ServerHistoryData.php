<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Konventix\GameOps\Models\ServerSample;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A server's status history over a range (#760 slice 2, D-GOP-24): the
 * player curve in at most `MAX_POINTS` buckets, the outages (runs of
 * `online = false`; minutes without a sample are not an outage, they mean
 * nobody was polling), the share of sampled minutes the server answered and
 * the busiest minute. Counts only, no names.
 */
#[TypeScript]
final class ServerHistoryData extends Data
{
    public const int MAX_POINTS = 240;

    /** Samples further apart than this belong to different outages. */
    private const int OUTAGE_GAP_MINUTES = 3;

    /**
     * @param  list<ServerHistoryPointData>  $points
     * @param  list<ServerOutageData>  $outages
     */
    public function __construct(
        public readonly string $from,
        public readonly string $to,
        public readonly int $samples,
        public readonly ?float $uptimePercent,
        public readonly ?int $peakPlayers,
        public readonly array $points,
        public readonly array $outages,
    ) {}

    /**
     * @param  Collection<int, ServerSample>  $samples  one server, ordered by minute
     */
    public static function ofSamples(Collection $samples, CarbonImmutable $from, CarbonImmutable $to): self
    {
        $total = $samples->count();
        $online = $samples->where('online', true)->count();
        $bucketMinutes = max(1, (int) ceil(max(1, $from->diffInMinutes($to)) / self::MAX_POINTS));

        $points = array_values($samples
            ->groupBy(fn (ServerSample $sample): int => intdiv($sample->minute->getTimestamp(), $bucketMinutes * 60))
            ->map(function (Collection $bucket, int $slot) use ($bucketMinutes): ServerHistoryPointData {
                $anyOnline = $bucket->contains('online', true);

                return new ServerHistoryPointData(
                    at: CarbonImmutable::createFromTimestampUTC($slot * $bucketMinutes * 60)->toIso8601String(),
                    online: $anyOnline,
                    players: $anyOnline ? $bucket->max('players') : null,
                    maxPlayers: $anyOnline ? $bucket->max('max_players') : null,
                    latencyMs: $anyOnline && $bucket->whereNotNull('latency_ms')->isNotEmpty() ? (int) round((float) $bucket->avg('latency_ms')) : null,
                );
            })
            ->all());

        return new self(
            from: $from->toIso8601String(),
            to: $to->toIso8601String(),
            samples: $total,
            uptimePercent: $total === 0 ? null : round($online / $total * 100, 1),
            peakPlayers: $samples->max('players'),
            points: $points,
            outages: self::outages($samples),
        );
    }

    /**
     * @param  Collection<int, ServerSample>  $samples
     * @return list<ServerOutageData>
     */
    private static function outages(Collection $samples): array
    {
        $outages = [];
        /** @var CarbonImmutable|null $start */
        $start = null;
        /** @var CarbonImmutable|null $last */
        $last = null;

        foreach ($samples as $sample) {
            if ($start !== null && $last !== null && ($sample->online || $last->diffInMinutes($sample->minute) > self::OUTAGE_GAP_MINUTES)) {
                $outages[] = self::outage($start, $last, false);
                $start = null;
                $last = null;
            }

            if (! $sample->online) {
                $start ??= $sample->minute;
                $last = $sample->minute;
            }
        }

        // An outage still open at the last sample is ongoing.
        if ($start !== null && $last !== null) {
            $outages[] = self::outage($start, $last, true);
        }

        return $outages;
    }

    private static function outage(CarbonImmutable $start, CarbonImmutable $last, bool $ongoing): ServerOutageData
    {
        $end = $last->addMinute();

        return new ServerOutageData($start->toIso8601String(), $end->toIso8601String(), (int) $start->diffInMinutes($end), $ongoing);
    }
}
