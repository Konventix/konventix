<?php

declare(strict_types=1);

namespace Konventix\Platform\Console\Commands;

use Illuminate\Console\Command;
use Konventix\Platform\Reconciliation\DriftFinding;
use Konventix\Platform\Reconciliation\Reconciler;

/**
 * `konventix:reconcile` (#172): reports where the modules' read models disagree
 * (a paid order without a confirmed registration, a confirmed registration
 * without an admission, an admission without a paid order, Commerce's check-in
 * read model against Admission).
 *
 * **Read-only, on purpose.** It writes nothing: no repair mode, no scheduled
 * auto-fix. Where money is involved the operator decides which side is right.
 * Drift is made visible by the output and the exit code (0 clean, 1 drift),
 * which is also what a scheduler or a health check can act on.
 *
 * Safe on large tables: each check scans in keyset-paged chunks (`--chunk`),
 * one short plain select per page, no transaction and no row lock; nothing
 * but a page of findings is held in memory. Rows younger than `--grace`
 * minutes are skipped, because the other side may still be on its way (queued
 * listeners are eventually consistent by design, ADR-0004).
 *
 * The modules stay behind their boundary (ADR-0004): each answers about its
 * own tables through a tagged `DriftSource`, Platform only compares.
 */
final class ReconcileCommand extends Command
{
    protected $signature = 'konventix:reconcile
        {--brand= : Only this brand (ULID)}
        {--only=* : Only these checks (keys, repeatable)}
        {--grace=15 : Skip rows younger than this many minutes (listeners still in flight)}
        {--chunk=500 : Rows per page of a scan}
        {--limit=50 : Findings printed per check (the count is always complete)}
        {--json : Machine-readable report}';

    protected $description = 'Report read-model drift between Registration, Commerce and Admission (read-only; #172).';

    public function handle(Reconciler $reconciler): int
    {
        $only = array_values(array_filter((array) $this->option('only')));
        $brand = $this->option('brand') === null ? null : (string) $this->option('brand');
        $chunk = max(1, (int) $this->option('chunk'));
        $limit = max(0, (int) $this->option('limit'));
        $settledBefore = now()->subMinutes(max(0, (int) $this->option('grace')));

        $report = [];
        $drift = 0;

        foreach ($reconciler->checks() as $check) {
            if ($only !== [] && ! in_array($check->key(), $only, true)) {
                continue;
            }

            if (! $reconciler->available($check)) {
                $report[] = ['check' => $check->key(), 'title' => $check->title(), 'skipped' => true, 'count' => 0, 'findings' => []];

                continue;
            }

            $count = 0;
            $findings = [];

            /** @var DriftFinding $finding */
            foreach ($reconciler->run($check, $settledBefore, $brand, $chunk) as $finding) {
                $count++;

                if (count($findings) < $limit) {
                    $findings[] = ['brand_id' => $finding->brandId, 'subject_id' => $finding->subjectId, 'detail' => $finding->detail];
                }
            }

            $drift += $count;
            $report[] = ['check' => $check->key(), 'title' => $check->title(), 'skipped' => false, 'count' => $count, 'findings' => $findings];
        }

        if ($this->option('json')) {
            $this->line((string) json_encode(['drift' => $drift, 'checks' => $report], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->render($report, $drift);
        }

        return $drift === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  list<array{check: string, title: string, skipped: bool, count: int, findings: list<array{brand_id: string|null, subject_id: string, detail: string}>}>  $report
     */
    private function render(array $report, int $drift): void
    {
        foreach ($report as $entry) {
            if ($entry['skipped']) {
                $this->line("[skipped] {$entry['title']} (a module it reads is not installed)");

                continue;
            }

            $this->line(($entry['count'] === 0 ? '[ok]      ' : '[DRIFT]   ')."{$entry['title']}: {$entry['count']}");

            foreach ($entry['findings'] as $finding) {
                $this->line("          {$finding['subject_id']} (brand {$finding['brand_id']}): {$finding['detail']}");
            }

            if ($entry['count'] > count($entry['findings'])) {
                $this->line('          ... and '.($entry['count'] - count($entry['findings'])).' more (raise --limit)');
            }
        }

        $drift === 0
            ? $this->info('No drift found.')
            : $this->error("{$drift} drifted record(s). Nothing was changed.");
    }
}
