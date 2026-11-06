<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Platform\Http\Middleware\EnsureOperatorHost;

return [

    /*
    |--------------------------------------------------------------------------
    | Horizon Name
    |--------------------------------------------------------------------------
    |
    | This name appears in notifications and in the Horizon UI. Unique names
    | can be useful while running multiple instances of Horizon within an
    | application, allowing you to identify the Horizon you're viewing.
    |
    */

    'name' => env('HORIZON_NAME'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Domain
    |--------------------------------------------------------------------------
    |
    | This is the subdomain where Horizon will be accessible from. If this
    | setting is null, Horizon will reside under the same domain as the
    | application. Otherwise, this value will serve as the subdomain.
    |
    */

    'domain' => env('HORIZON_DOMAIN'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Path
    |--------------------------------------------------------------------------
    |
    | This is the URI path where Horizon will be accessible from. Feel free
    | to change this path to anything you like. Note that the URI will not
    | affect the paths of its internal API that aren't exposed to users.
    |
    */

    'path' => env('HORIZON_PATH', 'admin/horizon'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Connection
    |--------------------------------------------------------------------------
    |
    | This is the name of the Redis connection where Horizon will store the
    | meta information required for it to function. It includes the list
    | of supervisors, failed jobs, job metrics, and other information.
    |
    */

    'use' => 'default',

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Prefix
    |--------------------------------------------------------------------------
    |
    | This prefix will be used when storing all Horizon data in Redis. You
    | may modify the prefix when you are running multiple installations
    | of Horizon on the same server so that they don't have problems.
    |
    */

    'prefix' => env(
        'HORIZON_PREFIX',
        Str::slug(env('APP_NAME', 'laravel'), '_').'_horizon:'
    ),

    /*
    |--------------------------------------------------------------------------
    | Horizon Route Middleware
    |--------------------------------------------------------------------------
    |
    | These middleware will get attached onto each Horizon route, giving you
    | the chance to add your own middleware to this list or change any of
    | the existing middleware. Or, you can simply stick with this list.
    |
    */

    // ADR-0029: the console lives on the operator's own host, and these
    // dashboards are part of it. `EnsureOperatorHost` 404s them on every brand
    // host — without it `web` alone would happily serve this dashboard at
    // sxlan.de, since ResolveBrand resolves that host perfectly well. A 404
    // rather than a 403, because their existence is nobody's business there.
    'middleware' => [
        'web',
        EnsureOperatorHost::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Queue Wait Time Thresholds
    |--------------------------------------------------------------------------
    |
    | This option allows you to configure when the LongWaitDetected event
    | will be fired. Every connection / queue combination may have its
    | own, unique threshold (in seconds) before this event is fired.
    |
    */

    'waits' => [
        'redis:default' => 60,
    ],

    /*
    |--------------------------------------------------------------------------
    | Job Trimming Times
    |--------------------------------------------------------------------------
    |
    | Here you can configure for how long (in minutes) you desire Horizon to
    | persist the recent and failed jobs. Typically, recent jobs are kept
    | for one hour while all failed jobs are stored for an entire week.
    |
    */

    'trim' => [
        'recent' => 60,
        'pending' => 60,
        'completed' => 60,
        'recent_failed' => 10080,
        'failed' => 10080,
        'monitored' => 10080,
    ],

    /*
    |--------------------------------------------------------------------------
    | Silenced Jobs
    |--------------------------------------------------------------------------
    |
    | Silencing a job will instruct Horizon to not place the job in the list
    | of completed jobs within the Horizon dashboard. This setting may be
    | used to fully remove any noisy jobs from the completed jobs list.
    |
    */

    'silenced' => [
        // App\Jobs\ExampleJob::class,
    ],

    'silenced_tags' => [
        // 'notifications',
    ],

    /*
    |--------------------------------------------------------------------------
    | Metrics
    |--------------------------------------------------------------------------
    |
    | Here you can configure how many snapshots should be kept to display in
    | the metrics graph. This will get used in combination with Horizon's
    | `horizon:snapshot` schedule to define how long to retain metrics.
    |
    */

    'metrics' => [
        'trim_snapshots' => [
            'job' => 24,
            'queue' => 24,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Fast Termination
    |--------------------------------------------------------------------------
    |
    | When this option is enabled, Horizon's "terminate" command will not
    | wait on all of the workers to terminate unless the --wait option
    | is provided. Fast termination can shorten deployment delay by
    | allowing a new instance of Horizon to start while the last
    | instance will continue to terminate each of its workers.
    |
    */

    'fast_termination' => false,

    /*
    |--------------------------------------------------------------------------
    | Memory Limit (MB)
    |--------------------------------------------------------------------------
    |
    | This value describes the maximum amount of memory the Horizon master
    | supervisor may consume before it is terminated and restarted. For
    | configuring these limits on your workers, see the next section.
    |
    */

    // The master process boots the whole application, about 60 MB as of 0.41.0. Horizon exits
    // with code 12 above this limit, so a low value is a crash loop, not a slow leak.
    'memory_limit' => (int) env('HORIZON_MASTER_MEMORY_LIMIT', 128),

    /*
    |--------------------------------------------------------------------------
    | Queue Worker Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may define the queue worker settings used by your application
    | in all environments. These supervisors and settings handle all your
    | queued jobs and will be provisioned by Horizon during deployment.
    |
    */

    'defaults' => [
        'supervisor-1' => [
            'connection' => 'redis',
            'queue' => ['default'],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 1,
            'timeout' => 60,
            'nice' => 0,
        ],

        // The waiting room's own queue (ADR-0047 point 5, Task 13),
        // separate from `supervisor-1` so a rush admitting a thousand
        // arrivals never starves whatever else the default queue is
        // carrying. `timeout: 30` — an admission batch is a handful of
        // Redis calls plus one lock; anything past that means the lock
        // itself is stuck, not that the batch is merely large.
        'waiting-room' => [
            'connection' => 'redis',
            'queue' => ['waiting-room'],
            'balance' => 'auto',
            'maxProcesses' => 1,
            'timeout' => 30,
        ],

        // Mail and every other Messaging send (ADR-0048) run on their own
        // queue so a rush admitting a thousand arrivals and a batch of a
        // thousand mails never starve each other. `timeout: 75` — it must stay
        // below the redis connection's `retry_after` of 90 (config/queue.php),
        // or Redis hands the job to a second worker while the first is still
        // in its SMTP handshake and the payer gets the invoice twice; 75
        // seconds is still generous for a handshake plus a ZUGFeRD
        // attachment. This is the largest timeout in the file: deployments
        // size their termination grace period from it (ADR-0049 §7).
        'messaging' => [
            'connection' => 'redis',
            'queue' => ['messaging'],
            'balance' => 'auto',
            'maxProcesses' => 1,
            'timeout' => 75,
        ],

        // GameOps (design §12): every job is one bounded HTTP call to
        // Spawnpoint or TMT2 — lease, configure, release — so `timeout: 60`
        // covers a 10-second client timeout with its retries and stays below
        // the redis connection's `retry_after` of 90, or a second worker
        // would request a second lease while the first is still waiting.
        'game-ops' => [
            'connection' => 'redis',
            'queue' => ['game-ops'],
            'balance' => 'auto',
            'maxProcesses' => 1,
            'timeout' => 60,
        ],

        // Document rendering (invoice and credit-note PDFs, ZUGFeRD): CPU-bound,
        // nobody waits for it. A `nice`d supervisor of its own, so a rush's
        // admission batches (`waiting-room`) and mail (`messaging`) are never
        // starved by it. `timeout: 60` stays below the redis `retry_after` of 90.
        'low' => [
            'connection' => 'redis',
            'queue' => ['low'],
            'balance' => 'auto',
            'maxProcesses' => 1,
            'memory' => 128,
            'timeout' => 60,
            'nice' => 10,
        ],
    ],

    'environments' => [
        'production' => [
            'supervisor-1' => [
                'maxProcesses' => 10,
                'balanceMaxShift' => 1,
                'balanceCooldown' => 3,
            ],

            'waiting-room' => [
                'maxProcesses' => 2,
            ],

            'messaging' => [
                'maxProcesses' => 2,
            ],

            'game-ops' => [
                'maxProcesses' => 2,
            ],

            'low' => [
                'maxProcesses' => 2,
            ],
        ],

        'local' => [
            'supervisor-1' => [
                'maxProcesses' => 3,
            ],

            'waiting-room' => [
                'maxProcesses' => 2,
            ],

            'messaging' => [
                'maxProcesses' => 1,
            ],

            'game-ops' => [
                'maxProcesses' => 1,
            ],

            'low' => [
                'maxProcesses' => 1,
            ],
        ],

        // Every other environment name — `staging`, `testing`, the
        // `undeclared` APP_ENV falls back to, a typo. Horizon matches these
        // keys with `Str::is`, in order, and a name that matches nothing
        // starts a master with no supervisors at all: no error, no failed
        // job, just queues nobody works. ADR-0053 made "anything but
        // production" a family of names, so the plan needs this arm; the
        // first staging day on dev ran zero supervisors for want of it
        // (GitLab #160). Keep it last, or it shadows the arms above.
        '*' => [
            'supervisor-1' => [
                'maxProcesses' => 3,
            ],

            'waiting-room' => [
                'maxProcesses' => 2,
            ],

            'messaging' => [
                'maxProcesses' => 1,
            ],

            'game-ops' => [
                'maxProcesses' => 1,
            ],

            'low' => [
                'maxProcesses' => 1,
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | File Watcher Configuration
    |--------------------------------------------------------------------------
    |
    | The following list of directories and files will be watched when using
    | the `horizon:listen` command. Whenever any directories or files are
    | changed, Horizon will automatically restart to apply all changes.
    |
    */

    'watch' => [
        'app',
        'bootstrap',
        'config/**/*.php',
        'database/**/*.php',
        'public/**/*.php',
        'resources/**/*.php',
        'routes',
        'composer.lock',
        'composer.json',
        '.env',
    ],
];
