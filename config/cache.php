<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Konventix\Competition\Data\BoardBlockData;
use Konventix\Competition\Data\BoardData;
use Konventix\Competition\Data\BoardDemandBoxData;
use Konventix\Competition\Data\BoardPauseData;
use Konventix\Competition\Data\BoardPersonData;
use Konventix\Competition\Data\BoardPersonMatchData;
use Konventix\Competition\Data\BoardPhaseData;
use Konventix\Competition\Data\BoardPlanData;
use Konventix\Competition\Data\BoardRoundData;
use Konventix\Competition\Data\BoardRowData;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Cache Store
    |--------------------------------------------------------------------------
    |
    | This option controls the default cache store that will be used by the
    | framework. This connection is utilized if another isn't explicitly
    | specified when running a cache operation inside the application.
    |
    */

    'default' => env('CACHE_STORE', 'database'),

    /*
    |--------------------------------------------------------------------------
    | Cache Stores
    |--------------------------------------------------------------------------
    |
    | Here you may define all of the cache "stores" for your application as
    | well as their drivers. You may even define multiple stores for the
    | same cache driver to group types of items stored in your caches.
    |
    | Supported drivers: "array", "database", "file", "memcached",
    |                    "redis", "dynamodb", "storage", "octane",
    |                    "session", "failover", "null"
    |
    */

    'stores' => [

        'array' => [
            'driver' => 'array',
            'serialize' => false,
        ],

        'database' => [
            'driver' => 'database',
            'connection' => env('DB_CACHE_CONNECTION'),
            'table' => env('DB_CACHE_TABLE', 'cache'),
            'lock_connection' => env('DB_CACHE_LOCK_CONNECTION'),
            'lock_table' => env('DB_CACHE_LOCK_TABLE'),
        ],

        'file' => [
            'driver' => 'file',
            'path' => storage_path('framework/cache/data'),
            'lock_path' => storage_path('framework/cache/data'),
        ],

        'storage' => [
            'driver' => 'storage',
            'disk' => env('CACHE_STORAGE_DISK'),
            'path' => env('CACHE_STORAGE_PATH', 'framework/cache/data'),
        ],

        'memcached' => [
            'driver' => 'memcached',
            'persistent_id' => env('MEMCACHED_PERSISTENT_ID'),
            'sasl' => [
                env('MEMCACHED_USERNAME'),
                env('MEMCACHED_PASSWORD'),
            ],
            'options' => [
                // Memcached::OPT_CONNECT_TIMEOUT => 2000,
            ],
            'servers' => [
                [
                    'host' => env('MEMCACHED_HOST', '127.0.0.1'),
                    'port' => env('MEMCACHED_PORT', 11211),
                    'weight' => 100,
                ],
            ],
        ],

        'redis' => [
            'driver' => 'redis',
            'connection' => env('REDIS_CACHE_CONNECTION', 'cache'),
            'lock_connection' => env('REDIS_CACHE_LOCK_CONNECTION', 'default'),
        ],

        'persistent' => [
            'driver' => 'redis',
            // The noeviction instance (spec §3): idempotency replays, maintenance
            // mode, dedupe markers and quota counters must survive the cache
            // instance's LRU eviction. Its own connection and database
            // (config/database.php), so flushing this store is a FLUSHDB of
            // its own keys only, never of the queues and sessions.
            'connection' => env('REDIS_PERSISTENT_CACHE_CONNECTION', 'persistent'),
            'lock_connection' => env('REDIS_PERSISTENT_CACHE_CONNECTION', 'persistent'),
            // Its own prefix: on a single shared instance its keys never mix with
            // the cache store's, so neither can read or clear the other's.
            'prefix' => env('CACHE_PERSISTENT_PREFIX', Str::slug((string) env('APP_NAME', 'konventix')).'-persistent-'),
        ],

        'dynamodb' => [
            'driver' => 'dynamodb',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
            'table' => env('DYNAMODB_CACHE_TABLE', 'cache'),
            'endpoint' => env('DYNAMODB_ENDPOINT'),
        ],

        'octane' => [
            'driver' => 'octane',
        ],

        'failover' => [
            'driver' => 'failover',
            'stores' => [
                'database',
                'array',
            ],
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Cache Key Prefix
    |--------------------------------------------------------------------------
    |
    | When utilizing the APC, database, memcached, Redis, and DynamoDB cache
    | stores, there might be other applications using the same cache. For
    | that reason, you may prefix every cache key to avoid collisions.
    |
    */

    'prefix' => env('CACHE_PREFIX', Str::slug((string) env('APP_NAME', 'konventix')).'-cache-'),

    /*
    |--------------------------------------------------------------------------
    | Rate Limiter Store
    |--------------------------------------------------------------------------
    |
    | The store `RateLimiter` counts in. Named explicitly (spec §3) so it stays
    | on the evictable cache store when the deployment splits Valkey; a lost
    | counter only forgives a few requests. It follows CACHE_STORE unless
    | CACHE_LIMITER_STORE says otherwise, which is `redis` in every deployment
    | and `array` in the suite, exactly as before this key existed.
    |
    */

    'limiter' => env('CACHE_LIMITER_STORE', env('CACHE_STORE', 'database')),

    /*
    |--------------------------------------------------------------------------
    | Brand Data Store
    |--------------------------------------------------------------------------
    |
    | The store Platform's `BrandCache` keeps per-brand request data in (spec
    | 0.24.0 §4a): host lookups, identity, menu, footer, theme options and
    | navigation flags, each keyed under a per-brand version a write bumps.
    | Every value is rebuildable, so it belongs on the evictable cache
    | instance. Follows CACHE_STORE unless CACHE_BRAND_STORE says otherwise —
    | `redis` in every deployment, `array` in the suite.
    |
    */

    'brand_store' => env('CACHE_BRAND_STORE', env('CACHE_STORE', 'database')),

    /*
    |--------------------------------------------------------------------------
    | Persistent Store
    |--------------------------------------------------------------------------
    |
    | The store for what must not be evicted (spec 0.24.0 §3): idempotency
    | replays and their locks, "already notified" markers, mail quota
    | counters. Read by name from here, never hard-coded, so modules agree on
    | it without importing one another (ADR-0004). `persistent` in every
    | deployment; phpunit.xml sets `array`, so each test starts empty and
    | parallel workers never share a counter on the one Redis server.
    |
    */

    'persistent_store' => env('CACHE_PERSISTENT_STORE', 'persistent'),

    /*
    |--------------------------------------------------------------------------
    | Serializable Classes
    |--------------------------------------------------------------------------
    |
    | This value determines the classes that can be unserialized from cache
    | storage. By default, no PHP classes will be unserialized from your
    | cache to prevent gadget chain attacks if your APP_KEY is leaked.
    |
    | An allowlist rather than the skeleton's `false`, and deliberately not
    | `true`. Nothing in app/ or app-modules/ caches an object (they cache
    | nothing at all), but Laravel Pulse remembers every dashboard card's rows
    | for five seconds as a Collection of stdClass rows, with a CarbonImmutable
    | on the servers and exceptions cards. With `false` a cache hit hands the
    | card an `__PHP_Incomplete_Class`, and the poll dies with "The script tried
    | to call a method on an incomplete object" — a 500 on roughly every third
    | Livewire update of /admin/pulse, the polls that landed inside the window,
    | while the lazy first loads (always a miss) rendered fine. The three
    | classes below are what Pulse stores and nothing more; add to the list
    | when something else genuinely has to cache an object, and say what.
    |
    | The seven `Board*Data` classes are `BoardCache::remember()`'s payload
    | (board design §6): a competition board, cached whole for five minutes
    | so `RefreshBoard`'s forget-and-ping is the only thing that invalidates
    | it early. Without them here every *second* read of a cached board —
    | the poll's second tick, a page reload, `competition:board-tick`'s own
    | warm re-read — came back `__PHP_Incomplete_Class` and 500'd, while a
    | miss (always the first read) rendered fine, exactly Pulse's failure
    | mode above; found measuring the tick's warm-read budget (#363).
    |
    */

    'serializable_classes' => [
        Collection::class,
        CarbonImmutable::class,
        stdClass::class,
        BoardData::class,
        BoardRowData::class,
        BoardPhaseData::class,
        BoardBlockData::class,
        BoardRoundData::class,
        BoardPlanData::class,
        BoardPauseData::class,
        // The participant lens (task 29, board design §5.3).
        BoardPersonData::class,
        BoardPersonMatchData::class,
        // The demand and collision rows (task 31, board design §5.4).
        BoardDemandBoxData::class,
    ],

];
