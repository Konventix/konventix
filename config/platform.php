<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Signups
    |--------------------------------------------------------------------------
    |
    | Whether this instance lets strangers create accounts at all — the
    | e-mail/password form and the social completion step alike. The
    | operator's own switch (console, Operator settings; `operators.
    | signups_open`) sits below this one: the environment can force signups
    | closed for an instance that should never take a stranger's account (a
    | test system on a public host), and the console can only close them
    | further, never re-open what the environment closed. Read through
    | `Konventix\Platform\Operators\OperatorSettings::signupsOpen()`, which
    | is the one place both halves are combined.
    |
    */

    'signups' => [
        'enabled' => (bool) env('SIGNUPS_ENABLED', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Guest page cache
    |--------------------------------------------------------------------------
    |
    | Anonymous GETs of the public pages that opt in (route middleware
    | `guest-page-cache`) are served from the brand cache store for `ttl`
    | seconds (spec 0.24.0 §4b, `ServeGuestPageCache`). A request with the
    | brand's session cookie or a remember cookie never reads or writes it.
    | `PAGE_CACHE_ENABLED=false` is the rollback; `php artisan
    | page-cache:clear {brand?}` empties it without one.
    |
    */

    'page_cache' => [
        'enabled' => (bool) env('PAGE_CACHE_ENABLED', true),
        'ttl' => (int) env('PAGE_CACHE_TTL', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Unattached uploads
    |--------------------------------------------------------------------------
    |
    | A protected upload with no MediaUsage row and no module row carrying
    | it is deleted by `media:prune-unattached` (daily) once it is older than
    | this many days (#426). An upload is stored before the row that will
    | carry it, so the period must outlast any form a person leaves open.
    |
    */

    'media' => [
        'unattached_upload_days' => (int) env('UNATTACHED_UPLOAD_DAYS', 7),
    ],

    /*
    |--------------------------------------------------------------------------
    | Console search
    |--------------------------------------------------------------------------
    |
    | `statement_timeout_ms` bounds each pass of each search source with
    | SET LOCAL, so one slow source loses its own group and not the search
    | (#677, ADR-0099). `total_budget_ms` bounds the whole search: the sources
    | run one after another inside one transaction that holds a PgBouncer
    | server connection, so once the budget is spent the remaining sources
    | are skipped (the answer is `incomplete`), fuzzy passes go first, and
    | the statement timeout shrinks to the budget left. `word_similarity` is `pg_trgm.word_similarity_threshold`
    | for the fuzzy pass: how much of a typed word must be found in a stored
    | value. Both are set per transaction, never per session: the app connects
    | through PgBouncer in transaction mode.
    |
    */

    'search' => [
        'statement_timeout_ms' => (int) env('SEARCH_STATEMENT_TIMEOUT_MS', 2000),
        'total_budget_ms' => (int) env('SEARCH_TOTAL_BUDGET_MS', 4000),
        'word_similarity' => (float) env('SEARCH_WORD_SIMILARITY', 0.5),
    ],

    /*
    |--------------------------------------------------------------------------
    | Storage endpoint hosts
    |--------------------------------------------------------------------------
    |
    | A token may not point a brand's own object storage at a loopback,
    | link-local, private or single-label host (`InternalEndpointGuard`, a
    | check at save time). An instance that really uses an internal S3
    | endpoint lists its host names here, comma separated in the environment
    | (`STORAGE_ALLOWED_ENDPOINT_HOSTS=garage,minio.corp.example`). Empty by
    | default. The console is not restricted.
    |
    | #753: a name checked at save time can be pointed inside afterwards
    | (DNS rebinding). `recheck_endpoint_on_build` runs the same check again
    | whenever a brand's own disk is built and refuses the disk when the
    | endpoint now fails it. Off by default: a brand's endpoint the console
    | saved may be internal on purpose, and the check costs a DNS lookup per
    | disk and request. Switch it on with `STORAGE_RECHECK_ENDPOINT_ON_BUILD=true`
    | (list internal hosts in `allowed_endpoint_hosts` first).
    |
    */

    'storage' => [
        'recheck_endpoint_on_build' => (bool) env('STORAGE_RECHECK_ENDPOINT_ON_BUILD', false),
        'allowed_endpoint_hosts' => array_values(array_filter(array_map(trim(...), explode(',', (string) env('STORAGE_ALLOWED_ENDPOINT_HOSTS', ''))))),
    ],

];
