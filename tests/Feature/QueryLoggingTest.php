<?php

declare(strict_types=1);

use App\Observability\CorrelationId;
use App\Observability\QueryLogging;
use App\Observability\ResetQueryDuration;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\LazyLoadingViolationException;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Konventix\Platform\Models\Brand;
use Laravel\Octane\Events\RequestReceived;

/**
 * Production query logging (0.24.0, spec §5): `db.slow_query`,
 * `db.slow_request_queries` and `db.lazy_load`, all off by default.
 */
afterEach(function (): void {
    // Model's lazy-loading switches are static; put back what
    // AppServiceProvider set for the testing environment.
    $this->app['env'] = 'testing';
    Model::handleLazyLoadingViolationUsing(null);
    Model::shouldBeStrict(true);
});

/**
 * Every message logged from here on, for the assertions that something was
 * not logged (a spy cannot say "never" for a matcher).
 *
 * @return ArrayObject<int, string>
 */
function queryLoggingMessages(): ArrayObject
{
    $messages = new ArrayObject;
    Event::listen(MessageLogged::class, function (MessageLogged $logged) use ($messages): void {
        $messages[] = $logged->message;
    });

    return $messages;
}

function queryLoggingLines(string $message): Closure
{
    return fn (string $logged, array $context = []): bool => $logged === $message;
}

it('logs nothing about queries by default', function (): void {
    expect(config('database.slow_query_ms'))->toBe(0)
        ->and(config('database.log_lazy_loading'))->toBeFalse();

    $messages = queryLoggingMessages();
    QueryLogging::register($this->app);

    DB::select('select pg_sleep(0.01)');

    expect(array_filter($messages->getArrayCopy(), fn (string $message): bool => str_starts_with($message, 'db.')))->toBe([]);
});

it('logs a slow query with placeholders, never its bindings, and the correlation id', function (): void {
    config(['database.slow_query_ms' => 1]);
    CorrelationId::assign('slow-query-probe-01');
    Log::spy();
    QueryLogging::register($this->app);

    DB::select('select ?::text as email, pg_sleep(0.01)', ['someone@example.test']);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context = []): bool => $message === 'db.slow_query'
            && $context['time_ms'] >= 1
            && $context['connection'] === 'pgsql'
            && $context['sql'] === 'select ?::text as email, pg_sleep(0.01)'
            && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'someone@example.test')
            && $context['correlation_id'] === 'slow-query-probe-01'
            && array_key_exists('location', $context))
        ->once();
});

it('leaves fast queries alone', function (): void {
    config(['database.slow_query_ms' => 5000]);
    $messages = queryLoggingMessages();
    QueryLogging::register($this->app);

    DB::select('select 1');

    expect($messages->getArrayCopy())->not->toContain('db.slow_query');
});

it('logs a request whose queries add up past the threshold once, and again after Octane starts the next request', function (): void {
    config(['database.slow_query_ms' => 5000, 'database.slow_request_queries_ms' => 5]);
    Log::spy();
    QueryLogging::register($this->app);
    QueryLogging::resetQueryDuration(app('db'));

    DB::select('select pg_sleep(0.01)');
    DB::select('select pg_sleep(0.01)');

    Log::shouldHaveReceived('warning')->withArgs(queryLoggingLines('db.slow_request_queries'))->once();

    // The next Octane request: the listener in config/octane.php resets the total.
    (new ResetQueryDuration)->handle(new RequestReceived($this->app, $this->app, Request::create('/')));
    expect(DB::connection()->totalQueryDuration())->toBe(0.0);

    DB::select('select pg_sleep(0.01)');

    Log::shouldHaveReceived('warning')->withArgs(queryLoggingLines('db.slow_request_queries'))->twice();
});

it('wires the reset listener into Octane request handling', function (): void {
    expect(config('octane.listeners.'.RequestReceived::class))->toContain(ResetQueryDuration::class);
});

it('logs a production lazy load once per model and relation instead of throwing', function (): void {
    Brand::factory()->count(3)->create();

    $this->app['env'] = 'production';
    Model::shouldBeStrict(false);
    config(['database.log_lazy_loading' => true]);
    Log::spy();
    QueryLogging::register($this->app);

    $brands = Brand::query()->get();

    foreach ($brands as $brand) {
        expect($brand->operator)->not->toBeNull();
    }

    // Still the same request: the per-request set holds even without the cache marker.
    Cache::store()->forget('db.lazy_load:'.Brand::class.'.operator');
    Brand::query()->get()->each(fn (Brand $brand) => $brand->operator);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context = []): bool => $message === 'db.lazy_load'
            && $context['model'] === Brand::class
            && $context['relation'] === 'operator'
            && array_key_exists('correlation_id', $context))
        ->once();
});

it('rate-limits a lazy-load line across requests through the cache', function (): void {
    Brand::factory()->count(2)->create();

    $this->app['env'] = 'production';
    Model::shouldBeStrict(false);
    config(['database.log_lazy_loading' => true]);
    Log::spy();
    QueryLogging::register($this->app);

    Brand::query()->get()->each(fn (Brand $brand) => $brand->operator);
    $this->app->forgetScopedInstances();
    Brand::query()->get()->each(fn (Brand $brand) => $brand->operator);

    Log::shouldHaveReceived('warning')->withArgs(queryLoggingLines('db.lazy_load'))->once();

    // The marker lives in the evictable default store; once it is gone the next request logs again.
    Cache::store()->forget('db.lazy_load:'.Brand::class.'.operator');
    $this->app->forgetScopedInstances();
    Brand::query()->get()->each(fn (Brand $brand) => $brand->operator);

    Log::shouldHaveReceived('warning')->withArgs(queryLoggingLines('db.lazy_load'))->twice();
});

it('keeps throwing on a lazy load outside production even with lazy-load logging on', function (): void {
    Brand::factory()->count(2)->create();

    config(['database.log_lazy_loading' => true]);
    QueryLogging::register($this->app);

    Brand::query()->get()->first()?->operator;
})->throws(LazyLoadingViolationException::class);

it('logs a slow statement once per ten seconds per worker and counts what it held back', function (): void {
    config(['database.slow_query_ms' => 1]);
    Log::spy();
    QueryLogging::register($this->app);

    foreach (range(1, 3) as $ignored) {
        DB::select('select pg_sleep(0.002)');
    }

    // Another statement has its own budget.
    DB::select('select 2, pg_sleep(0.002)');

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context = []): bool => $message === 'db.slow_query' && $context['sql'] === 'select pg_sleep(0.002)' && $context['suppressed'] === 0)
        ->once();
    Log::shouldHaveReceived('warning')->withArgs(queryLoggingLines('db.slow_query'))->twice();

    $this->travel(QueryLogging::SLOW_QUERY_EVERY_SECONDS + 1)->seconds();
    DB::select('select pg_sleep(0.002)');

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context = []): bool => $message === 'db.slow_query' && $context['sql'] === 'select pg_sleep(0.002)' && $context['suppressed'] === 2)
        ->once();
});

it('tracks a bounded number of statements and forgets the oldest first', function (): void {
    config(['database.slow_query_ms' => 1]);
    Log::spy();
    QueryLogging::register($this->app);

    DB::select('select 0 as probe, pg_sleep(0.002)');

    foreach (range(1, QueryLogging::SLOW_QUERY_FINGERPRINTS) as $i) {
        DB::select("select {$i} as probe, pg_sleep(0.001)");
    }

    // The first statement was pushed out, so it logs again at once.
    DB::select('select 0 as probe, pg_sleep(0.002)');

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context = []): bool => $message === 'db.slow_query' && $context['sql'] === 'select 0 as probe, pg_sleep(0.002)')
        ->twice();
});

it('does not log a lazy load on a model that no longer exists or was just created', function (): void {
    Brand::factory()->count(2)->create();

    $this->app['env'] = 'production';
    Model::shouldBeStrict(false);
    config(['database.log_lazy_loading' => true]);
    $messages = queryLoggingMessages();
    QueryLogging::register($this->app);

    // Only a hydrated collection carries the lazy-loading guard; these are
    // the two states Laravel's own handler exempts (a deleted row, a row an
    // upsert-style call just inserted).
    [$gone, $fresh] = Brand::query()->get()->all();
    $gone->exists = false;
    $fresh->wasRecentlyCreated = true;
    $gone->operator;
    $fresh->operator;

    expect($messages->getArrayCopy())->not->toContain('db.lazy_load');

    // The guard itself is live: an ordinary hydrated model still logs.
    Brand::query()->get()->each(fn (Brand $brand) => $brand->operator);
    expect($messages->getArrayCopy())->toContain('db.lazy_load');
});
