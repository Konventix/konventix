<?php

declare(strict_types=1);

namespace App\Observability;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Production query logging (0.24.0, spec §5): what a slow page or an N+1
 * looks like in VictoriaLogs, joined to the request by its correlation id.
 *
 * - `db.slow_query` — one query slower than `database.slow_query_ms`
 *   (0 = off, the default). The SQL is the statement as prepared, with `?`
 *   placeholders: bindings are never logged, so an e-mail address or a name
 *   in a `where` cannot reach the log. The app inlines no values into SQL
 *   (the only raw fragments are sort directions and constant expressions).
 *   Throttled per worker to one line per statement (`sha1` of the SQL) per
 *   {@see SLOW_QUERY_EVERY_SECONDS}; the next line carries `suppressed`, the
 *   lines it stands for. A slow database makes every query slow at once,
 *   and one line per query per request would be the log's own outage.
 * - `db.slow_request_queries` — once per request or job whose queries on the
 *   default connection add up to more than `database.slow_request_queries_ms`.
 *   Octane resets the running total on `RequestReceived`
 *   (`ResetQueryDuration`), a worker on `JobProcessing`; without that a
 *   long-lived worker's total only ever grows and the line fires once per
 *   process, for whichever request crossed the line first.
 * - `db.lazy_load` — production only, with `database.log_lazy_loading`: the
 *   lazy load still happens (a page keeps working) but is logged, once per
 *   `model.relation` per request and at most once a minute across pods, the
 *   latter through the default — evictable — cache store: an evicted marker
 *   only means one more line. A model that does not exist yet or was just
 *   created is not a violation (Laravel's own handler exempts it; a custom
 *   callback has to repeat that). Outside production
 *   `Model::shouldBeStrict()` keeps throwing, which says more than a log
 *   line.
 *
 * Each line carries `location`, the first frame under `app/` or
 * `app-modules/`, so the line points at the code that issued the query.
 */
final class QueryLogging
{
    public const int SLOW_QUERY_EVERY_SECONDS = 10;

    /** At most this many statements are tracked; the oldest is forgotten first. */
    public const int SLOW_QUERY_FINGERPRINTS = 500;

    /**
     * When each statement was last logged and how many lines were held back
     * since, keyed by `sha1($sql)`. Static on purpose: it throttles this
     * worker's log output, it holds only hashes of SQL with placeholders —
     * no bindings, nothing of any request — and it is capped at
     * {@see SLOW_QUERY_FINGERPRINTS} entries, so it neither leaks one
     * request into the next under Octane nor grows without bound.
     *
     * @var array<string, array{at: float, suppressed: int}>
     */
    private static array $slowQueriesSeen = [];

    public static function register(Application $app): void
    {
        self::$slowQueriesSeen = [];

        $slowQueryMs = (int) config('database.slow_query_ms', 0);

        if ($slowQueryMs > 0) {
            self::logSlowQueries($slowQueryMs);
            self::logSlowRequests((int) config('database.slow_request_queries_ms', 1000));
        }

        if ((bool) config('database.log_lazy_loading', false) && $app->isProduction()) {
            self::logLazyLoading($app);
        }
    }

    /**
     * Starts the per-request total of every resolved connection at zero and
     * lets `whenQueryingForLongerThan` fire again for the new request or job.
     */
    public static function resetQueryDuration(DatabaseManager $db): void
    {
        foreach ($db->getConnections() as $connection) {
            $connection->resetTotalQueryDuration();
            $connection->allowQueryDurationHandlersToRunAgain();
        }
    }

    private static function logSlowQueries(int $thresholdMs): void
    {
        DB::listen(static function (QueryExecuted $query) use ($thresholdMs): void {
            if ($query->time < $thresholdMs) {
                return;
            }

            $suppressed = self::throttleSlowQuery($query->sql);

            if ($suppressed === null) {
                return;
            }

            Log::warning('db.slow_query', [
                'time_ms' => round($query->time, 1),
                'connection' => $query->connectionName,
                'sql' => $query->sql,
                'suppressed' => $suppressed,
                'correlation_id' => CorrelationId::current(),
                'location' => self::location(),
            ]);
        });
    }

    /**
     * Null when this statement was logged less than
     * {@see SLOW_QUERY_EVERY_SECONDS} ago (the line is counted instead);
     * otherwise how many lines were held back since the last one.
     */
    private static function throttleSlowQuery(string $sql): ?int
    {
        $fingerprint = sha1($sql);
        $now = (float) now()->format('U.u');
        $seen = self::$slowQueriesSeen[$fingerprint] ?? null;

        if ($seen !== null && $now - $seen['at'] < self::SLOW_QUERY_EVERY_SECONDS) {
            self::$slowQueriesSeen[$fingerprint]['suppressed']++;

            return null;
        }

        // Re-inserted at the end, so the first entry is always the oldest.
        unset(self::$slowQueriesSeen[$fingerprint]);

        if (count(self::$slowQueriesSeen) >= self::SLOW_QUERY_FINGERPRINTS) {
            unset(self::$slowQueriesSeen[array_key_first(self::$slowQueriesSeen)]);
        }

        self::$slowQueriesSeen[$fingerprint] = ['at' => $now, 'suppressed' => 0];

        return $seen['suppressed'] ?? 0;
    }

    private static function logSlowRequests(int $thresholdMs): void
    {
        DB::whenQueryingForLongerThan($thresholdMs, static function (Connection $connection): void {
            Log::warning('db.slow_request_queries', [
                'total_ms' => round($connection->totalQueryDuration(), 1),
                'connection' => $connection->getName(),
                'correlation_id' => CorrelationId::current(),
            ]);
        });

        Event::listen(JobProcessing::class, static function (): void {
            self::resetQueryDuration(app('db'));
        });
    }

    private static function logLazyLoading(Application $app): void
    {
        $app->scoped(LazyLoadsSeen::class);

        Model::preventLazyLoading();
        Model::handleLazyLoadingViolationUsing(static function (Model $model, string $relation): void {
            // Nothing to load eagerly for a model that is not in the database
            // yet or was just inserted: Laravel's default handler exempts it.
            if (! $model->exists || $model->wasRecentlyCreated) {
                return;
            }

            $key = $model::class.'.'.$relation;

            if (! app(LazyLoadsSeen::class)->first($key)) {
                return;
            }

            try {
                if (! Cache::store()->add('db.lazy_load:'.$key, 1, 60)) {
                    return;
                }
            } catch (Throwable) {
                // The rate limit is a courtesy; without the cache, log anyway.
            }

            Log::warning('db.lazy_load', [
                'model' => $model::class,
                'relation' => $relation,
                'correlation_id' => CorrelationId::current(),
                'location' => self::location(),
            ]);
        });
    }

    /**
     * The first stack frame in the application's own code — `app/` or
     * `app-modules/`, never `vendor/` and never this class — as
     * `path:line` relative to the base path.
     */
    private static function location(): ?string
    {
        $base = base_path().DIRECTORY_SEPARATOR;

        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 50) as $frame) {
            $file = $frame['file'] ?? null;

            if ($file === null || $file === __FILE__ || ! str_starts_with($file, $base)) {
                continue;
            }

            $relative = substr($file, strlen($base));

            if (str_starts_with($relative, 'app/') || (str_starts_with($relative, 'app-modules/') && ! str_contains($relative, '/vendor/'))) {
                return $relative.':'.($frame['line'] ?? 0);
            }
        }

        return null;
    }
}
