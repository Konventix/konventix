# Performance release 0.24.0 — design

Status: approved in conversation 2026-10-12 (operator). Spans three repos: the app
(`konventix-poc`), the chart (`konventix-helm`) and the GitOps repo
(`fleet-workloads`). Afterwards: a k6 load test on the DEV instance.

## Goal

Make Konventix fast and stable under a ticket-sale rush on the real cluster, and make
slow paths visible in production, before measuring with k6 at 1 000, 2 500, 5 000 and
10 000 concurrent users.

Baseline (2026-10-12, dev, guest home page `sxlan.dev.konventix.de/`): TTFB 0.36–0.57 s.
The only load test so far ran on one dev container (40 VUs, ~5 % failures, collapse to
~22 req/s under a 200-connection burst).

## Non-goals

SSR on/off and PHP JIT stay as they are until k6 numbers exist. No CDN. No ingress-level
proxy cache (would need cluster-admin changes to the ingress controllers). No change to
the waiting-room algorithm.

## Facts the design rests on (surveys 2026-10-12)

- Web pods: `--workers=auto` sees the node's 8 cores (`cpu.max = max`), request 100m CPU,
  memory limit 1 GiB → 8 workers in 1 GiB. No HPA. No startupProbe.
- Postgres: CNPG `Cluster/konventix-db` (dev: `apps/konventix/database.yaml`, staging:
  `apps/konventix-stage/database.yaml`), 2 instances, no `resources`, no
  `postgresql.parameters` → `max_connections` 100, BestEffort QoS. CNPG 1.30 with the
  Pooler CRD installed, no Pooler yet. The image ships `pg_stat_statements` and
  `auto_explain`. The app gets its DB host from the ExternalSecret `konventix-database`
  (`host: konventix-db-rw`).
- App DB usage is transaction-pooling-safe: only `pg_advisory_xact_lock`, no `SET`, no
  LISTEN/NOTIFY, no temp tables, no persistent PDO. PDO uses server-side prepares, so
  PgBouncer needs `max_prepared_statements > 0` (≥ 1.21). `config/database.php` sets
  `search_path => 'public'`, which issues a `SET` on every connect.
- Valkey: one instance per environment (valkey Helm chart 0.11.0, Valkey 9.1.1, primary +
  replica, AOF, `noeviction`, no maxmemory, no resources), Fleet bundles
  `apps/konventix-valkey` and `apps/konventix-stage-valkey`, password
  secret `konventix-redis`. Everything shares it: sessions (DB 0), queue/Horizon (0),
  cache (1), waiting room (2), promphp metrics (0, 2 Lua EVALs per request), Pulse ingest
  (0), cache locks (0), presence (0). `IdempotencyKey` keeps replay bodies in the cache
  store.
- Every guest request starts a session (Redis GET+SETEX, `Set-Cookie` session + XSRF).
  `HandleInertiaRequests::share()` plus `ResolveBrand` run ~8–12 queries before the
  controller (host→brand, identity, nav + Pennant DB checks, brand menu, footer ×2, theme
  options). The CSP nonce (`SecurityHeaders`, per request) is in the HTML body and header.
- Hashed build assets (`/build/assets/*`) are served with an ETag but no `Cache-Control`.
- `docker/entrypoint.sh` runs `config:cache route:cache view:cache event:cache` on every
  pod start of every role (ADR-0049 §2, `bootstrap/cache` is an emptyDir).
- Production has no lazy-loading guard, no slow-query log; Pulse thresholds 1000 ms.
- PSP SDK calls (Stripe, Mollie, Unzer) run inside the checkout request with no explicit
  timeout. The FrankenPHP base image tag floats (`1-php8.5-bookworm`).
- Dev sends real mail (netcup SMTP, allowlist); staging uses Mailpit
  (`mailpit-smtp.mailpit.svc.cluster.local:1025`).

## 1. Web pod sizing (chart + fleet values)

- Chart values `roles.web.workers` and `maxRequests` already exist; set explicitly:
  `workers: 4`, `maxRequests: 1000`.
- Web resources: requests `cpu: 1`, `memory: 1536Mi`; limits `memory: 2Gi`; still no CPU
  limit. Horizon: requests `cpu: 250m`, `memory: 768Mi` (limit unchanged). Scheduler,
  Pulse, Reverb unchanged.
- Add a `startupProbe` on `/up` to the web role (period 2 s, failureThreshold 30), so the
  liveness probe cannot kill a starting pod and readiness is not gated on a fixed delay.
- HPA on (chart template exists): min 2, max 6, target CPU 70 %, with a scale-up policy
  that allows doubling every 30 s and a 300 s scale-down stabilisation window.
- The chart default changes from `workers: auto` to an explicit `4`; the values comment
  says that `auto` counts the node's cores, not the pod's CPU share.
- The numbers are starting values; the k6 run decides the final ones.

## 2. Connection pooling and Postgres tuning (fleet + chart + app)

Fleet, per environment, in the same file as the Cluster:

- `Pooler/konventix-db-pooler`: `cluster: konventix-db`, `type: rw`, `instances: 2`,
  `pgbouncer.poolMode: transaction`, parameters `max_client_conn: "1000"`,
  `default_pool_size: "40"`, `min_pool_size: "5"`, `reserve_pool_size: "10"`,
  `max_prepared_statements: "200"`, `server_idle_timeout: "300"`. Pod resources
  requests `cpu: 100m`, `memory: 64Mi`, limit memory `256Mi`; pod anti-affinity across
  nodes.
- Cluster `resources`: requests `cpu: 500m`, `memory: 2Gi`; limits `memory: 4Gi`.
- Cluster `postgresql.parameters`: `max_connections: "200"`, `shared_buffers: "512MB"`,
  `effective_cache_size: "1536MB"`, `work_mem: "16MB"`, `maintenance_work_mem: "128MB"`,
  `log_min_duration_statement: "250"`, `pg_stat_statements.max: "5000"`,
  `pg_stat_statements.track: "top"`, `auto_explain.log_min_duration: "1000"`,
  `auto_explain.log_analyze: "off"`. CNPG manages `shared_preload_libraries` for
  `pg_stat_statements` / `auto_explain` when their parameters are set; the extension
  `pg_stat_statements` is created by a migration (`CREATE EXTENSION IF NOT EXISTS`) that
  tolerates a missing library.
  These changes restart the instances (switchover); apply on dev first.
- The ExternalSecret `konventix-database` template: `host: konventix-db-pooler` instead of
  `konventix-db-rw`, and an additional key `direct_host: konventix-db-rw`.
- Observability (outside the konventix namespaces, approved): a `VMPodScrape` for pooler
  pods (label `cnpg.io/poolerName`, port `metrics`) in `infrastructure/observability`,
  plus the PgBouncer panels on the existing CNPG dashboard or a small new one.

Chart:

- New optional value `database.directHostKey` (default `direct_host`): when the secret has
  that key, the migrate Job (and any backup CronJob) uses it as `DB_HOST`; all other roles
  use `host`. Without the key, behaviour is unchanged.

App:

- Remove `search_path` from the pgsql connection in `config/database.php` (the default
  search path resolves to `public`); this drops the per-connect `SET`. Verify migrations
  and the test suite are unaffected.
- `docs/helm-chart-requirements.md` gets the pooler contract (transaction mode,
  `max_prepared_statements`, direct host for migrate/backup).

## 3. Valkey split (fleet + chart + app)

Four instances per environment (Valkey runs commands on one thread, so separate instances
spread the load across cores and isolate failure modes):

| Instance (fullnameOverride) | Holds | Persistence / eviction | Replica |
|---|---|---|---|
| `konventix-valkey` (existing) | sessions, queue/Horizon, cache locks, Pulse ingest, presence, idempotency store, maintenance store | AOF everysec, `noeviction`, `maxmemory 1gb` | yes (as today) |
| `konventix-valkey-cache` | cache store, rate limiter, guest page cache, data caches | none (`appendonly no`, `save ""`), `allkeys-lru`, `maxmemory 768mb` | no |
| `konventix-valkey-waiting-room` | waiting room | AOF everysec, `noeviction`, `maxmemory 256mb` | yes |
| `konventix-valkey-metrics` | promphp registry | none, `noeviction`, `maxmemory 128mb` | no |

- New Fleet bundles (dev + staging): `apps/konventix-valkey-cache`,
  `apps/konventix-valkey-waiting-room`, `apps/konventix-valkey-metrics` and the
  `…-musterverein-stage-…` copies, same chart/version/password secret
  (`konventix-redis`), metrics sidecar on (auto-scraped), resources: requests
  `cpu: 100m` / memory = maxmemory + 25 %, limit memory = maxmemory × 1.5; the existing
  instance gets resources too. The app HelmOps `dependsOn` lists the new bundles.
- Chart: new values `redis.instances.{cache,waitingRoom,metrics}.host` (+ optional
  `port`), each defaulting to `redis.host`; configmap emits `REDIS_CACHE_HOST`,
  `REDIS_WAITING_ROOM_HOST`, `REDIS_METRICS_HOST` (+ ports). Schema updated.
  With nothing set, behaviour is identical to today (single host, current DB numbers).
- App `config/database.php`: each connection (`default`, `cache`, `waiting-room`,
  `metrics`) reads its own `*_HOST`/`*_PORT`/`*_DB`, falling back to `REDIS_HOST`/
  `REDIS_PORT`. The Reverb scaling block keeps the default connection.
- New cache store `persistent` (redis driver on its own `persistent` connection: the
  `default` noeviction server, its own database `REDIS_PERSISTENT_DB` = 3, own prefix — so
  `cache:clear persistent` is never a FLUSHDB of the queues and sessions):
  `IdempotencyKey` replay bodies, `APP_MAINTENANCE_STORE`, Commerce's deferred-order
  notice markers and Messaging's mail quota counters move to it. Modules read the store's
  name from `cache.persistent_store` (`array` in the suite). The rate limiter explicitly
  uses the evictable `redis` store (`cache.limiter`).
- A connection that names its own host no longer inherits `REDIS_URL` (a URL outranks
  host and port); it takes its own `*_URL` if it needs one.
- `docs/helm-chart-requirements.md` B6/D2: the eviction contract is per instance now
  (queue, sessions, locks, idempotency, waiting room must sit on a `noeviction` instance;
  cache may evict).

## 4. Public page performance (app + chart)

### 4a. Cache what every request computes

A per-brand data cache (cache store `redis` = the evictable instance), keyed with a
per-brand version (`brand-cache:v:{brandId}`) that is bumped on writes to the source data;
plus a TTL (10 min) as a safety net. Never an in-process static (Octane).

- Host → (operator id, brand id) resolution in `BrandHostResolver` (forget on brand-domain
  or operator `admin_host` change).
- `BrandIdentityResolver::forBrand`, footer links/columns (`HandleInertiaRequests`
  footerLinks/footerColumns incl. the rendered blocks), brand menu entries (the cached
  value is the full entry list; the per-viewer `PageAccess` filter runs after the cache),
  theme options in `ThemeSelectionResolver`, navigation module/feature visibility (Pennant
  checks per brand; bump on feature activate/deactivate).
- Target: a guest request runs at most 2 queries before the controller (pinned by a
  query-count test, see §7).

### 4b. Guest page cache

A middleware `ServeGuestPageCache` (platform module), registered after `ResolveBrand` and
before `StartSession`, opt-in per route via a route middleware alias
`guest-page-cache:{seconds}`:

- Applies only to GET/HEAD, when the request carries no session cookie of the resolved
  brand (`<app>_<slug>_session`) and no `remember_web_*` cookie, the route opted in, and
  the env switch `PAGE_CACHE_ENABLED` (chart value `pageCache.enabled`, default true) is on.
- Key: `page:{brandId}:{brandVersion}:{assetVersion}:{sha1(host|path|sorted query|
  X-Inertia|X-Inertia-Version|X-Inertia-Partial-Component|X-Inertia-Partial-Data|
  X-Inertia-Partial-Except|cookie sidebar_state|cookie appearance|cookie cookie_preferences)}`.
- Fill on a miss: run the rest of the stack, cache only a 200 whose `Cache-Control` is not
  `private`/`no-store`, strip `Set-Cookie` from both the stored and the served response,
  replace the request's CSP nonce in the body with the placeholder `__KX_CSP_NONCE__` and
  the request correlation id with `__KX_CORRELATION_ID__` before storing.
- Hit: replace the placeholders with this request's nonce (the one `SecurityHeaders`
  generated and put in the header) and correlation id; add `X-Page-Cache: hit` (miss on
  fill). `SecurityHeaders` (global, outside) still sets the CSP header with the same nonce.
- A guest served from the cache gets no session and no XSRF cookie. Pages that contain a
  guest-postable form must therefore not be cached: the controllers/renderers of such
  pages mark the response `Cache-Control: private` (e.g. a page-builder page with a form
  block), and login/register/password/consent/support-request routes never opt in.
- Opted-in routes (TTL 60 s): brand home/hub for guests, static pages, news index/show,
  announcements, events index/show, venue, event programme, public competition pages,
  gallery pages, public profile, policies, known issues. Not cached: shop and product
  pages (waiting-room gate), cart, checkout, pay, account pages, admin host.
- Invalidation: TTL 60 s; the brand version bump (§4a) also invalidates pages; a deploy
  invalidates through `assetVersion`. `php artisan page-cache:clear {brand?}` for
  operators.

### 4c. Static assets

The FrankenPHP/Caddy config used by Octane gets `Cache-Control: public, max-age=31536000,
immutable` for `/build/*` (hashed Vite output) — via a custom Caddyfile passed with
`--caddyfile` (keep the stock directives) or the equivalent supported Octane option.

### 4d. Hot-path query fixes

- `ShopController` product images: batch the `MediaItem` lookups (one `whereIn`) instead of
  `MediaLibrary::referenceFor` per product.
- `ExpressInterest::enteredTeamOf()` N+1 (competition/TODO.md).
- Index check for the queries of the paths in §7 (EXPLAIN on dev data); add indexes only
  where a sequential scan shows up on a table that grows with users/orders.

## 5. Slow-query and N+1 logging (app + fleet)

- Production: `Model::preventLazyLoading()` with
  `Model::handleLazyLoadingViolationUsing()` logging a warning `db.lazy_load` (model,
  relation, route/command, correlation id, first app frame), deduplicated per request and
  rate-limited per `model.relation` to one log line per minute (cache store). Non-production
  keeps `shouldBeStrict` (throwing).
- Slow queries: a `DB::listen` handler active when `DB_SLOW_QUERY_MS` > 0 (default 250 in
  production, 0 = off) logging `db.slow_query` (time, connection, SQL with bindings
  replaced by `?`, correlation id, first app frame). Per-request total:
  `DB::whenQueryingForLongerThan(1000)` → `db.slow_request_queries`; reset the connection's
  total query duration at the start of each Octane request.
- Pulse: `PULSE_SLOW_QUERIES_THRESHOLD=300`, `PULSE_SLOW_REQUESTS_THRESHOLD=500`,
  `PULSE_SLOW_JOBS_THRESHOLD=1000`, CacheInteractions sample rate 0.1 (chart values).
- Postgres side: `log_min_duration_statement`, `pg_stat_statements`, `auto_explain` (§2);
  logs reach VictoriaLogs via the existing vlagent.
- `docs/operations.md`: how to find slow queries (VictoriaLogs queries, `pg_stat_statements`
  top-N SQL, Pulse).

## 6. Cold start (app image)

- At image build: `route:cache`, `event:cache`, `view:cache` into a read-only image path
  (`/opt/konventix-cache/`), with `APP_ROUTES_CACHE`, `APP_EVENTS_CACHE` and
  `VIEW_COMPILED_PATH` pointing there (set in the Dockerfile).
- Before relying on it, prove route registration is environment-independent: compare
  `route:list --json` between the build environment and a dev pod; any route whose
  registration reads per-deployment config (domains, Horizon/Pulse paths) must be fixed or
  the route cache stays at runtime. Event discovery and Blade compilation are
  environment-independent.
- `docker/entrypoint.sh` keeps only `config:cache` (environment-dependent by design,
  ADR-0049 §2). For one release it keeps the old behaviour behind
  `KONVENTIX_RUNTIME_CACHES=true` (all four commands, runtime paths) as the rollback. Update ADR-0049 with an amendment and the `docker/php.ini` comment about
  `validate_timestamps=0`.

## 7. Further tweaks

- PSP timeouts: Stripe, Mollie and Unzer clients get explicit connect 5 s / total 15 s
  timeouts and at most 1 network retry, set through each SDK's supported configuration.
- Query budgets as tests (fail when exceeded): guest home, event landing, news show,
  shop index, cart show, waiting-room gate pass-through, logged-in hub. Budgets are set from
  the measured counts after §4a/§4d.
- Pin the FrankenPHP base image to an exact version tag.
- Metrics: keep promphp on its own Valkey (§3); no other change.

## 8. Load test on dev (after the release is on dev)

- Mail: dev `values.mail` → Mailpit (as staging), `dependsOn` mailpit. Check the dev DB for
  brand-level SMTP transports (ADR-0028 rows) and disable or repoint them for the test.
  Mailpit (`infrastructure/mailpit`, approved): memory limit 1Gi, `MP_MAX_MESSAGES` 50 000.
- k6 runs as Kubernetes Jobs in the `konventix` namespace (`grafana/k6` image, script from
  `tests/Load/ticket-rush.js`, adapted), split over several pods with
  `--execution-segment` so no single pod carries 10 000 VUs. Target: the public dev host
  through ingress-nginx-public.
- Waiting room per-IP cap (`WAITING_ROOM_IP_CAP`, 200/h for cookie-less arrivals) is
  raised on dev for the test window via the chart value; no synthetic X-Forwarded-For.
- Tiers: 1 000, 2 500, 5 000, 10 000 concurrent users, each a separate run with a data
  reset in between (test event with a fixed quota and a fixed product stock).
- Per tier, record: k6 summary (req/s, p50/p95/p99 per step, error rate), web pod count
  (HPA), CPU/memory per role, Postgres connections and pooler waits, Valkey CPU/ops per
  instance, slow-query and lazy-load log lines, quota/stock exactness (no oversell).
- Pass criteria per tier: no 5xx, error rate < 1 %, no oversell, cached guest pages p95
  < 300 ms, checkout start p95 < 2 s. A tier that fails names its first bottleneck in the
  report; tuning is a follow-up.
- Results go to `tests/Load/results/` and a GitLab issue comment.

## Rollout order

1. Fleet, dev: Postgres resources/parameters + Pooler (app still on `-rw`), the three new
   Valkey instances (idle), pooler scrape. Verify health. Then staging.
2. App 0.24.0 + chart 0.24.0 (all §1–§7 code; every new value defaults to today's
   behaviour). Fleet dev values switch: pooler host, Valkey hosts, web sizing/HPA, Pulse
   thresholds. Verify on dev; then staging the same.
3. Mail → Mailpit on dev, Mailpit sizing.
4. k6 tiers on dev.

## Rollback

- Pooler: ExternalSecret `host` back to `konventix-db-rw`.
- Valkey split: remove the per-instance hosts from the values (falls back to one host);
  the old instance still holds sessions/queue.
- Guest page cache: `pageCache.enabled: false`. Data caches: bump all brand versions with
  `php artisan page-cache:clear`.
- Logging: `DB_SLOW_QUERY_MS=0`; lazy-load logging off via `DB_LOG_LAZY_LOADING=false`.
- Cold start: unset `APP_ROUTES_CACHE` etc. → entrypoint behaviour of 0.23.x (keep the
  runtime branch in the entrypoint behind an env flag for one release).

## Risks

- Postgres parameter changes restart the instances (short write outage; CNPG switchover).
  Done on dev first, outside test windows.
- Guest page cache serving a personalised fragment to the wrong visitor: guarded by the
  "no session cookie" rule, the cookie-free stored response and the opt-in route list;
  tests cover a logged-in request never reading or writing the cache.
- Pages with guest forms cached without XSRF: guarded by the `Cache-Control: private`
  marker and route exclusions; a test posts a guest form after a cached page view.
- Transaction pooling and prepared statements: requires PgBouncer ≥ 1.21 (CNPG 1.30
  pooler image); verified on dev before staging.
