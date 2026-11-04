<?php

declare(strict_types=1);

namespace Konventix\Admission\Metrics;

use Konventix\Admission\Enums\LabelJobStatus;
use Konventix\Admission\Models\LabelJob;
use Konventix\Admission\Models\LabelStation;
use Konventix\Platform\Brands\BrandSlugs;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Observability\GaugeSnapshots;
use Spatie\Prometheus\Collectors\Collector;
use Spatie\Prometheus\Facades\Prometheus;

/**
 * Admission's snapshot gauges (ADR-0059, computed by `metrics:snapshot`, read
 * at scrape time): the label jobs waiting for a station, and the stations
 * among them that are not printing (#655, label-station#3).
 *
 * Both are per brand, never per station: a station is an event-day thing and
 * would only bloat the label set. A brand with a usable station always gets a
 * row, zero included, because the registry keeps the last value of a series
 * that stops being reported and an alert must see the stall end.
 *
 * "Stalled" is `LabelStation::stallReasonAt()`, the same definition as the
 * console's warning on the Label stations tab. Jobs expire after thirty
 * minutes, so the gauge clears by itself when nobody comes back for them.
 */
final class AdmissionGauges implements Collector
{
    private const array REASONS = ['printer_stopped', 'not_seen'];

    public function register(): void
    {
        $snapshots = app(GaugeSnapshots::class);
        $snapshots->define('admission', fn (): array => $this->labelGauges());

        Prometheus::addGauge('Open label jobs')
            ->name('admission_label_jobs_open')
            ->label('brand')
            ->helpText('Label jobs waiting for a station (pending or fetched, not yet expired).')
            ->value($snapshots->reader('admission', 'admission_label_jobs_open'));

        Prometheus::addGauge('Stalled label stations')
            ->name('admission_label_stations_stalled')
            ->label('brand')
            ->label('reason')
            ->helpText('Active label stations with open jobs that are not printing them, by reason.')
            ->value($snapshots->reader('admission', 'admission_label_stations_stalled'));
    }

    /**
     * @return array<string, list<array{0: float|int, 1: list<string>}>>
     */
    private function labelGauges(): array
    {
        $now = now();
        $slugs = Brand::query()->pluck('slug', 'id');
        $slug = static fn (string $brandId): string => (string) ($slugs[$brandId] ?? BrandSlugs::UNKNOWN);

        /** @var array<string, int> $openByStation */
        $openByStation = LabelJob::withoutBrandScope()
            ->whereIn('status', [LabelJobStatus::Pending, LabelJobStatus::Fetched])
            ->where('created_at', '>', $now->copy()->subMinutes(LabelJob::EXPIRES_AFTER_MINUTES))
            ->selectRaw('label_station_id, count(*) as open')
            ->groupBy('label_station_id')
            ->pluck('open', 'label_station_id')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();

        $open = [];
        $stalled = [];

        foreach (LabelStation::withoutBrandScope()->whereNull('revoked_at')->get() as $station) {
            if (! $station->isUsableAt($now)) {
                continue;
            }

            $brand = $slug($station->brand_id);
            $jobs = $openByStation[$station->id] ?? 0;
            $open[$brand] = ($open[$brand] ?? 0) + $jobs;
            $stalled[$brand] ??= array_fill_keys(self::REASONS, 0);

            $reason = $station->stallReasonAt($now, $jobs);

            if ($reason !== null) {
                $stalled[$brand][$reason]++;
            }
        }

        $openRows = [];
        $stalledRows = [];

        foreach ($open as $brand => $count) {
            $openRows[] = [$count, [$brand]];
        }

        foreach ($stalled as $brand => $reasons) {
            foreach ($reasons as $reason => $count) {
                $stalledRows[] = [$count, [$brand, $reason]];
            }
        }

        return [
            'admission_label_jobs_open' => $openRows,
            'admission_label_stations_stalled' => $stalledRows,
        ];
    }
}
