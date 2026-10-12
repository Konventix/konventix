<?php

declare(strict_types=1);

namespace App\Observability;

use Illuminate\Support\Facades\Log;
use Konventix\Platform\Observability\MetricCatalog;
use Prometheus\CollectorRegistry;
use Prometheus\MetricFamilySamples;
use Prometheus\RenderTextFormat;
use Prometheus\Sample;
use Spatie\Prometheus\Actions\RenderCollectorsAction;

/**
 * Renders `/metrics` so that one stored series of the wrong shape can never
 * take the whole scrape down (0.24.0).
 *
 * promphp's Redis adapter keeps a metric's label names in a `__meta` field of
 * the metric's hash, and a counter writes that field exactly once — when its
 * key first joins the index set — and never again. When a release adds a
 * label (0.23.5 gave `community_shoutbox_broadcasts_total` a `kind`), the
 * shared metrics Redis still says two labels while the new code writes three
 * values; the renderer's `array_combine()` then throws a `ValueError` on that
 * one sample and every scrape answers 500 — on dev from the first shoutbox
 * broadcast after the rollout until the Redis was flushed. Gauges and
 * histograms rewrite `__meta` on write, so for them the old-shaped values
 * are the ones left behind.
 *
 * The catalogue (`MetricCatalog`) is what the code writes today, so it is the
 * truth for the label names of every catalogued metric: samples whose value
 * count matches it are rendered under the catalogue's names, whatever the
 * stored meta says; samples of any other shape are left out. An uncatalogued
 * metric keeps its stored names under the same count check. A skipped metric
 * is logged once per process as `metrics.samples_skipped`, not on every
 * scrape.
 */
final class RenderMetrics extends RenderCollectorsAction
{
    /**
     * Metric names already reported as carrying skipped samples, per process.
     * Static on purpose, like `Metrics::$lastReportedAt`: a ceiling on log
     * lines across every scrape an Octane worker answers, not request state.
     *
     * @var array<string, true>
     */
    private static array $reported = [];

    public function __construct(CollectorRegistry $registry, private readonly MetricCatalog $catalog)
    {
        parent::__construct($registry);
    }

    protected function renderRegistry(): string
    {
        $families = array_map($this->consistent(...), $this->registry->getMetricFamilySamples());

        $result = (new RenderTextFormat)->render($families);

        if (config('prometheus.wipe_storage_after_rendering')) {
            $this->registry->wipeStorage();
        }

        return $result;
    }

    /**
     * Test-only reset of the once-per-process report.
     */
    public static function forgetReported(): void
    {
        self::$reported = [];
    }

    private function consistent(MetricFamilySamples $family): MetricFamilySamples
    {
        $labelNames = $this->expectedLabelNames($family);
        $samples = [];
        $skipped = 0;

        foreach ($family->getSamples() as $sample) {
            if (count($sample->getLabelValues()) !== count($labelNames) + count($sample->getLabelNames())) {
                $skipped++;

                continue;
            }

            $samples[] = self::sampleData($sample);
        }

        if ($skipped > 0) {
            $this->reportSkipped($family, $labelNames, $skipped);
        }

        if ($skipped === 0 && $labelNames === $family->getLabelNames()) {
            return $family;
        }

        return new MetricFamilySamples([
            'name' => $family->getName(),
            'type' => $family->getType(),
            'help' => $family->getHelp(),
            'labelNames' => $labelNames,
            'samples' => $samples,
        ]);
    }

    /**
     * @return list<string>
     */
    private function expectedLabelNames(MetricFamilySamples $family): array
    {
        $prefix = 'konventix_';
        $name = $family->getName();

        if (str_starts_with($name, $prefix) && $this->catalog->has(substr($name, strlen($prefix)))) {
            return array_values($this->catalog->get(substr($name, strlen($prefix)))->labels);
        }

        return array_values($family->getLabelNames());
    }

    /**
     * @param  list<string>  $labelNames
     */
    private function reportSkipped(MetricFamilySamples $family, array $labelNames, int $skipped): void
    {
        if (isset(self::$reported[$family->getName()])) {
            return;
        }

        self::$reported[$family->getName()] = true;

        Log::warning('metrics.samples_skipped', [
            'metric' => $family->getName(),
            'labels' => $labelNames,
            'stored_labels' => $family->getLabelNames(),
            'skipped' => $skipped,
        ]);
    }

    /**
     * @return array{name: string, labelNames: array<int, string>, labelValues: array<int, mixed>, value: string}
     */
    private static function sampleData(Sample $sample): array
    {
        return [
            'name' => $sample->getName(),
            'labelNames' => $sample->getLabelNames(),
            'labelValues' => $sample->getLabelValues(),
            'value' => $sample->getValue(),
        ];
    }
}
