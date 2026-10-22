# Konventix Helm chart — requirements

Status: draft, 2026-08-28. Written from a read-through of the `konventix`
repository at commit `6b2da0b` (compose.yaml, `.env.example`, `config/`,
`bootstrap/app.php`, ADR-0002/0025/0028/0029/0043/0047, `docs/architecture/
overview.md`, the module providers and the observability provider).

Two audiences:

- **The konventix implementer** — section 1 is the list of things the
  application repository has to deliver before a chart can be installed and
  produce a working instance. Items are ordered by how hard they block.
- **The chart author** — sections 2–4 record the runtime contract the chart
  will implement, the external services it assumes, and the decisions still
  open.

## 0. Scope decided for this chart

- The chart deploys **application roles only**. PostgreSQL (CloudNativePG),
  Redis, object storage, SMTP, OpenBao, the External Secrets Operator, the
  ingress controller and cert-manager are **outside** the chart and referenced
  by name.
- The chart **never renders secret values from `values.yaml`**. Every secret
  is an existing Kubernetes `Secret` (created by ESO from OpenBao, or by CNPG
  for the database) that the chart references by name. Optionally the chart
  renders `ExternalSecret` objects pointing at OpenBao KV paths.
- One application image, one Deployment/Job per role via command override —
  exactly the topology `compose.yaml` already mirrors (ADR-0002, ADR-0025).

## 1. What konventix must deliver first

### B1 — A production container image (blocker)

There is no Dockerfile. The Sail runtime is development-only: it bind-mounts
the source, runs supervisord, and lets Octane **download the FrankenPHP
binary at first start** (the 167 MB gitignored `frankenphp` file in the repo
root is that download). Nothing of this is usable in a cluster.

The image must:

- Be **multi-stage**: composer `--no-dev --optimize-autoloader` (Telescope is
  `require-dev` and must be absent), `php artisan wayfinder:generate
  --with-form` (its output is gitignored), `npm ci && npm run build`
  (`build:ssr` too if B3 says yes — the Vite build needs network for the
  Bunny fonts plugin), then a runtime stage without Node and without dev
  tooling.
- Ship **FrankenPHP baked in** (`dunglas/frankenphp` base or the static
  binary), PHP **8.5** (see B14), and these extensions: `pdo_pgsql pgsql
  redis intl bcmath gmp gd zip sodium pcntl posix sockets mbstring xml curl
  fileinfo zlib opcache`. Add the `postgresql-client` (`pg_dump`, same major as
  the server) while `backup:run` includes the database (B10).
- Run as a **non-root user** and listen on an unprivileged port (chart default
  `8000`); no `setcap`, no port 80.
- Have an **entrypoint** that runs `php artisan config:cache route:cache
  view:cache event:cache` **at container start**, not at build. `config:cache`
  freezes the environment it sees, and the environment differs per
  deployment. Then `exec "$@"` so the role command is PID 1 and receives
  SIGTERM. `bootstrap/cache` therefore has to be writable at runtime (writable
  layer, or an emptyDir the entrypoint seeds with the build-time
  `packages.php`/`services.php`).
  *Since 0.24.0 (ADR-0049 §2 amendment of 2026-10-12):* the entrypoint runs
  `config:cache` and `route:cache` only; the event map and a compiled-view seed
  are built at image build under `/opt/konventix-cache`, and the seed is copied
  into `storage/framework/views` at start. `KONVENTIX_RUNTIME_CACHES=true`
  restores all four at start for one release. **The chart must pass each PHP
  role as `args:`, never `command:`** — `command:` replaces the ENTRYPOINT, and
  until chart 0.24.0 that is how every pod ran: with no cache at all.
- Point `XDG_CONFIG_HOME` / `XDG_DATA_HOME` at a writable tmp path (the chart
  mounts an emptyDir). compose.yaml points them at `config/` and `data/` in the
  repo, which is why `config/caddy` and `data/caddy` litter exists — in a
  read-only image FrankenPHP/Caddy would fail to write its autosave and
  instance id.
- Create the `public/storage` symlink at build (`storage:link`) — it is
  gitignored and load-bearing for local media disks (ADR-0043).
- Accept `APP_VERSION` / `SENTRY_RELEASE` as a build arg from the tag or
  commit (the footer and Sentry both read it).
- Be published to a registry with immutable tags; the chart's `image.tag`
  defaults to `appVersion`.

Where the Dockerfile lives is decision D7; the recommendation is the
konventix repository, next to `compose.yaml`, built by its CI.

**Delivered** (ADR-0049 §1): `Dockerfile`, `docker/entrypoint.sh` and
`.dockerignore`, built and smoked by `.gitlab-ci.yml` on every push to
`develop` and `main` and on every tag, published to
`registry.example.org/konventix/konventix` (#59, #121). A tag additionally names
the same digest after the chart's `appVersion` form — `0.4.2`, not `v0.4.2`.
`.github/workflows/image.yml` was deleted in 0.5.3 (#255): it published a
second, unscanned image to `ghcr.io/konventix/konventix` from the same refs
`.gitlab-ci.yml` guards, with no `needs` on the tests. GitLab is now the only
path to a published image.

### B2 — Runtime-configurable browser endpoint for Reverb (blocker)

`resources/js/app.ts` calls `configureEcho({ broadcaster: 'reverb', key })`.
Only the **key** comes from a shared Inertia prop per brand; host, port and
scheme fall back to `import.meta.env.VITE_REVERB_HOST/PORT/SCHEME`, which are
**baked into the JS bundle at image build**. A chart cannot set them, and one
image cannot serve two deployments.

ADR-0025 already states the target: the browser connects to
`wss://<brand-domain>/<path>` on the brand's own host and the proxy forwards
to the one Reverb backend. Deliver:

- `wsHost` derived from `window.location.hostname` (or a shared prop next to
  `reverb.key`), `wssPort`/`wsPort` from the page's port, `forceTLS` from the
  page's scheme, and a fixed `wsPath` (e.g. `/ws`) matched by
  `REVERB_SERVER_PATH` on the server.
- A written statement of which paths the ingress must route to the Reverb
  Service: the Pusher-protocol websocket path (`/app/{key}`, under the prefix
  above) on **every brand host**, and confirmation that the backend HTTP API
  (`/apps/{appId}/events`) is reached only cluster-internally via
  `REVERB_HOST`.

Server-side nothing changes: `REVERB_HOST/PORT/SCHEME` are the backend's
address of the Reverb Service (`http://konventix-reverb:8080`), and the
`brands` application provider reads brand rows from Postgres, so the reverb
role needs database access too.

**Delivered** (ADR-0049 §5): `resources/js/lib/reverbEndpoint.ts` derives
`wsHost`/port/`forceTLS` from `window.location` with a fixed `/ws` path, and
`resources/js/app.ts` now calls it instead of reading the Vite-baked
`VITE_REVERB_HOST/PORT/SCHEME` env vars.

### B3 — Inertia SSR: decide, and make it configurable (blocker if SSR stays on)

`config/inertia.php` hardcodes `ssr.enabled = true` and
`url = http://127.0.0.1:13714`. There is no SSR bundle, no Node runtime, and
no SSR process in compose. Under Octane every request would first try the SSR
gateway and fall back to client rendering.

Deliver `INERTIA_SSR_ENABLED` and `INERTIA_SSR_URL` env switches, and decide
D1. If SSR is a release feature: `npm run build:ssr` in the image, a Node
runtime (in the image or a second image), and the chart adds an `ssr` role
(`node bootstrap/ssr/ssr.mjs` or `php artisan inertia:start-ssr`) that the
web role reaches over a Service.

**Delivered** (ADR-0049 §6): `INERTIA_SSR_ENABLED`/`INERTIA_SSR_URL` in
`config/inertia.php`, defaulting to today's dev behaviour (`true`,
`http://127.0.0.1:13714`). D1 decided: the chart sets
`INERTIA_SSR_ENABLED=false` for the first release; the image still builds the
SSR bundle so a deployment can turn on the `ssr` role without a rebuild.

### B4 — Non-interactive first-run bootstrap (blocker)

Every web request resolves a brand from the `Host` header or 404s
(ADR-0001); the admin console lives on `operators.admin_host`, also a
database row (ADR-0029). A freshly migrated database has **no operator, no
admin host, no brand and no user**. Today those rows come from
`DatabaseSeeder` (a hard-coded "Konventix Dev Operator") or `konventix:seed`
(interactive demo data). A chart-installed instance therefore answers 404 on
every host and has nobody who can log in.

Deliver an idempotent, flag/env-driven command — e.g. `konventix:install
--operator-name= --admin-host= --admin-email= --admin-password-from-env=
[--brand-name= --brand-domain=]` — that creates the operator with its admin
host, the first operator-admin user (with the seeded "Operator Admin" role),
and optionally a first brand with its domains, and exits 0 without changes
when they already exist. The chart runs it as a post-install hook.

Related: `app-modules/platform/TODO.md` says **`permissions:sync` must run in
every deploy** and nothing automates it. Either fold it into
`konventix:migrate` (after the migration step, still behind `AUTO_MIGRATE`) or
confirm the chart may run `konventix:migrate && permissions:sync` in one Job.

**Delivered** (ADR-0049 §3–§4): `app/Console/Commands/InstallCommand.php`
(`konventix:install`), idempotent and env/flag-driven, run by the chart as a
post-install hook. `konventix:migrate`
(`app/Console/Commands/MigrateOnStartCommand.php`) now runs
`permissions:sync` after migrating, behind the same `AUTO_MIGRATE` gate, so
the chart's pre-upgrade Job stays one command.

### B5 — Horizon does not work the `messaging` queue (blocker for mail)

`Konventix\Messaging\Jobs\SendQueuedMessage` dispatches `onQueue('messaging')`.
`config/horizon.php` defines supervisors for `['default']` and
`['waiting-room']` only. Under Horizon (the only worker the compose and
production topology run) queued mail is never sent. Add a `messaging`
supervisor — and, since `docs/architecture/overview.md` promises "queue
workers split by queue name (long-running provisioning isolated with extended
timeout)", define the full queue list and per-queue timeouts now; the chart
sizes `terminationGracePeriodSeconds` from the largest timeout.

**Delivered** (ADR-0049 §7): a `messaging` supervisor added to
`config/horizon.php` beside `default` and `waiting-room`, each with its own
declared timeout; `tests/Feature/HorizonQueueCoverageTest.php` scans the
codebase for `onQueue(...)` literals and fails when one names a queue no
Horizon supervisor works.

**GameOps (0.20.0):** a `game-ops` supervisor, timeout 60 s, `maxProcesses`
2 in production. Every GameOps job is one bounded HTTP call to Spawnpoint or
TMT2, so no extended-timeout connection is needed and the largest timeout
the chart sizes `terminationGracePeriodSeconds` from is unchanged
(`messaging`'s 75).

**Low queue (0.24.2):** a `low` supervisor for invoice and credit-note PDF
rendering (`GenerateInvoiceDocument`): timeout 60 s, `maxProcesses` 2 in
production (1 locally), `nice` 10 so a rush's `waiting-room` and `messaging`
work is never starved by it, and roughly 256 MB of extra memory on the
Horizon pod for the two PDF renderers. Its backlog does not page through
`KonventixQueueBacklog` (`queue!="low"`); `KonventixLowQueueBacklog` fires
at 15 minutes instead. The largest timeout the chart sizes
`terminationGracePeriodSeconds` from is unchanged.

### B6 — Redis topology: three logical databases (decision D2)

Sessions/queue use DB 0, cache DB 1, the waiting room DB 2
(`REDIS_DB`, `REDIS_CACHE_DB`, `REDIS_WAITING_ROOM_DB`). Numbered databases
exist only on a **standalone** Redis: Redis Cluster supports DB 0 only, and
Sentinel-based failover is not configured in `config/database.php` (no
`sentinel` options). The chart will therefore assume a single-endpoint Redis
(operator-managed primary/replica is fine as long as the client sees one
address). If HA via Cluster is wanted later, the split has to move to key
prefixes on one database. Also required of the external Redis (ADR-0047 point
6, compose.yaml): `maxmemory-policy noeviction`, `appendonly yes`, AUTH.

**Answered, no code** (ADR-0049 Consequences): the chart assumes a
single-endpoint standalone Redis and the numbered-database split stays, as
this document's own D2 recommends; the external-Redis requirements
(`noeviction`, AOF, AUTH) stand as section 3 states them.

**Delivered (0.24.0, spec §3): the eviction contract is per instance.** The
single-endpoint rule now applies to each Redis/Valkey instance, not to the
deployment: the cache, waiting-room and metrics connections may each point at
their own standalone instance, and only the cache instance may evict. Five
connections in `config/database.php`, each with its own database number:

| Connection | Database (env, default) | Instance | Holds |
| --- | --- | --- | --- |
| `default` | `REDIS_DB`, 0 | shared, **noeviction**, AOF | sessions, queue and Horizon, cache locks (the `redis` store's `lock_connection` is `default`), Pulse ingest, presence |
| `persistent` | `REDIS_PERSISTENT_DB`, 3 | same server as `default`, **noeviction** | the `persistent` cache store: idempotency replays and their locks, the maintenance flag, "already notified" dedupe markers, mail quota counters, the webhook and health/Horizon heartbeats |
| `cache` | `REDIS_CACHE_DB`, 1 | own instance or shared; the only one that may run **`allkeys-lru`**, no persistence needed | the `redis` cache store, the rate limiter (`cache.limiter`), the brand data cache (`cache.brand_store`), the guest page cache |
| `waiting-room` | `REDIS_WAITING_ROOM_DB`, 2 | own instance or shared, **noeviction**, AOF | Commerce's waiting room |
| `metrics` | `REDIS_METRICS_DB`, falls back to `REDIS_DB` | own instance or shared, **noeviction**, no persistence needed | the promphp registry (no `OPT_PREFIX`) |

- `persistent` always shares the `default` server: it is a database of its
  own so a `cache:clear persistent` (a `FLUSHDB`) never takes the queues and
  sessions with it, and the store carries its own prefix
  (`CACHE_PERSISTENT_PREFIX`, default `<app-name>-persistent-`).
- `REDIS_CACHE_HOST/PORT/URL`, `REDIS_WAITING_ROOM_HOST/PORT/URL` and
  `REDIS_METRICS_HOST/PORT/URL` select an own instance; unset, each falls back
  to `REDIS_HOST`/`REDIS_PORT`/`REDIS_URL`, so a deployment that sets none of
  them behaves exactly as before. **A connection given its own host no longer
  inherits `REDIS_URL`** (a URL outranks host and port, and the shared one
  would silently win); give it its own `*_URL` if it needs one.
- Every connection takes its credentials from the same `REDIS_PASSWORD` /
  `REDIS_USERNAME`, so all instances share one secret (the `redis` group).
- Every connection gives up on a connect after `REDIS_CONNECT_TIMEOUT` (2 s)
  and on a reply after `REDIS_READ_TIMEOUT` (5 s) instead of PHP's 60 s
  `default_socket_timeout`, and reconnects within the `REDIS_MAX_RETRIES` /
  `REDIS_BACKOFF_*` budget, so a Valkey restart costs one failed call per
  worker rather than a dead worker until the pod restarts. The `cache`
  connection has its own, smaller budget (`REDIS_CACHE_MAX_RETRIES`,
  default 1): the brand cache and the guest page cache fail open — an
  unreachable cache instance makes them read the database and skip storing
  for 5 s per worker, logged as `cache.unavailable` at most once a minute
  per process — so a cache outage slows brand pages instead of failing
  them.
- A shared single instance stays supported and must then be `noeviction`
  for everything on it — eviction there would take sessions and queues.

### B7 — Backups: make them switchable (decision D4)

`ObservabilityServiceProvider` schedules `backup:run` / `backup:clean`
unconditionally, and `config/backup.php` always includes the database
(`env('DB_CONNECTION')`). On Kubernetes with CloudNativePG, database backups
are CNPG's job (Barman / volume snapshots). Deliver `BACKUP_ENABLED` (skips the
schedule) and `BACKUP_INCLUDE_DATABASE` (files only), so the chart can run
spatie/laravel-backup for `storage/` alone or not at all. If it stays on, the
image needs `pg_dump` (B1) and `BACKUP_DESTINATION_DISK` must name a disk that
is **not** the application's own bucket.

**Delivered** (ADR-0049 §8): `BACKUP_ENABLED` gates `config/backup.php`'s
`schedule_enabled`, read by `ObservabilityServiceProvider` before scheduling
`backup:clean`/`backup:run`; `BACKUP_INCLUDE_DATABASE` gates the `databases`
entry in the backup config. Defaults keep today's behaviour.

### B8 — Migration/rollout policy (decision D8)

The chart runs migrations in a Helm `pre-upgrade` Job while the previous
release's pods still serve traffic. Either the repository commits to
**expand/contract-compatible migrations** (new columns nullable or defaulted,
drops one release later), or the chart puts the app in maintenance mode around
the Job (`APP_MAINTENANCE_DRIVER=cache`, store `redis`, so `artisan down` is
cluster-wide — both are env-driven already). State the policy in the repo.

**Delivered** (ADR-0049 §9): the repository commits to expand/contract —
new columns nullable or defaulted, renames staged over two releases,
destructive drops one release after the code stops reading the column — with
the maintenance-mode toggle kept as the documented escape hatch for a
migration that cannot be shaped that way.

*Since 0.24.0:* the maintenance store is `persistent`
(`APP_MAINTENANCE_STORE=persistent`), not `redis`: the `redis` store sits on
the evictable cache instance (B6), whose LRU pass could lift an active down
flag. Do not switch stores while the instance is down — the flag stays behind
in the old one.

**Pooler (0.24.0, spec §2).** The application runs behind PgBouncer in
**transaction** mode (CNPG `Pooler`, `poolMode: transaction`). That works
because the application keeps no session state on a server connection:

- locks are transaction-scoped only (`pg_advisory_xact_lock`), never
  `pg_advisory_lock`;
- no `SET` on connect — the pgsql connection's `search_path` was removed in
  0.24.0 (the server default resolves to `public`), which also drops one
  round trip per transaction behind the pooler;
- no `LISTEN`/`NOTIFY`, no temporary tables, no session-level `SET`.

The application does not use named server-side prepared statements: the
pgsql connection sets `Pdo\Pgsql::ATTR_DISABLE_PREPARES`
(`DB_PGSQL_DISABLE_PREPARES`, default `true`), so PDO sends each query as an
unnamed `PQexecParams` with its parameters still bound on the server. Below
libpq 17 (the image's `pdo_pgsql` links 15.x) PDO would otherwise destroy a
named statement with a plain SQL `DEALLOCATE pdo_stmt_…` that PgBouncer does
not track — SQLSTATE 26000, and inside a transaction 25P02. With prepares
disabled any pool mode works; `max_prepared_statements` (the fleet sets 200)
is harmless and not required. DDL
and long-running work do not go through it: the migrate Job (and a backup
CronJob, if one is added) connects to the primary directly. The chart reads
that address from the database secret's key named by `database.directHostKey`
(default `direct_host`, e.g. `konventix-db-rw`) into `DB_DIRECT_HOST`, and the
Job's shell wrapper runs `export DB_HOST="${DB_DIRECT_HOST:-$DB_HOST}"` before
it calls the image entrypoint itself — the export must precede
`config:cache`, which freezes `DB_HOST`. Without the key (or with
`directHostKey: ""`) the Job uses `host` like every other role.

`pg_stat_statements` (for the slow-query views) needs a superuser to create
it, which the application role is not. Operations create it — on CNPG
through the `Database` resource's `spec.extensions` — and the
`platform` migration `2026_10_12_000000_create_pg_stat_statements_extension`
only tries: it skips a server without the extension's files, leaves an
existing one alone, and when the role may not create it (SQLSTATE 42501) it
logs a warning and the migration succeeds. The library itself is preloaded
through the cluster's `pg_stat_statements.*` parameters.

### B9 — Health check semantics in a cluster (minor)

Good news first: `/up` is registered outside the `web` group, so it survives
any `Host` and touches no database — usable as readiness/liveness for the web
role. `/health-json` is guarded by `X-Health-Secret` (404 when the secret is
unset) and host-agnostic — usable by an external monitor. Reverb ships `/up`
on its own port; when `REVERB_SERVER_PATH` is set the whole route set moves
under that prefix, so the probe path becomes `<path>/up` (`/ws/up` for the
`/ws` this document recommends). Horizon has `horizon:status`.

Two checks need a look: `UsedDiskSpaceCheck` measures the container's root
filesystem, which is ephemeral and shared with the node; point it at the
media volume when local disks are used, or make it skippable. `HealthCheck`
notifications go to `HEALTH_TO_ADDRESS` via the fallback mailer — fine, just
document it.

**Delivered** (ADR-0049 §11): `HEALTH_DISK_CHECK` (skip the check) and
`HEALTH_DISK_CHECK_PATH` (point it at a volume that matters) in
`config/health.php`.

### B10 — Version alignment (minor)

`composer.json` requires `php ^8.3`; CI and Sail run 8.5; `config/database.php`
imports `Pdo\Mysql`, which exists only from PHP 8.4. Pin `"php": "^8.5"` (or
`^8.4`) so the lockfile, CI and the image agree.

**Delivered** (ADR-0049 §10): `composer.json` pins `"php": "^8.5"`; the
lockfile, CI and the image now agree.

### B11 — Object storage is the cluster default (no code, but confirm)

Local disks put media, invoices and exports under `storage/app/…`, written by
**web and queue** pods (variants and PDFs are generated in jobs) and read by
web through the `public/storage` symlink. In Kubernetes that means one
ReadWriteMany volume mounted in every role — possible, but the chart's default
will be `MEDIA_DISK=media_s3`, `INVOICES_DISK=invoices_s3`,
`EXPORTS_DISK=exports_s3`. Confirm the S3 path has been exercised against
Hetzner or Garage with one endpoint and path-style addressing, and that
`storage:doctor` can run non-interactively as a Job (the chart will offer it
as a `helm test`).

**Answered, no code** (ADR-0049 Consequences): needs no code — `storage:doctor`
already runs non-interactively and the S3 path was exercised against Garage
in slice 17.

### B12 — `APP_KEY` custody (documentation)

Brand mail transports (ADR-0028), PSP keys (ADR-0046) and per-brand Reverb
secrets are encrypted at rest with `APP_KEY`. The chart never generates it;
it comes from OpenBao and must be stable for the life of the database.
Document the rotation procedure via `APP_PREVIOUS_KEYS` in the repo.

**Delivered** (ADR-0049 §12): `.env.example` documents `APP_KEY` custody —
generated once, held in the deployment's secret store, stable for the life
of the database — and the `APP_PREVIOUS_KEYS` rotation procedure, beside the
key itself.

### Already right — no change needed

- Every `env()` call sits in `config/` (`trustedproxy.php`, `health.php`,
  `database.auto_migrate`), so `config:cache` is safe.
- `konventix:migrate` with the `AUTO_MIGRATE` gate is exactly the Job the
  chart needs.
- `LOG_CHANNEL=stderr` exists (`LOG_STDERR_FORMATTER` for JSON); the chart
  sets it — the default `single` channel would write `storage/logs/konventix.log`.
- `TRUSTED_PROXIES` is config-driven; `X-Forwarded-Host/Proto` are trusted.
- Reverb apps come from brand rows (`REVERB_APP_PROVIDER=brands`); the
  `REVERB_APP_*` fallback credentials can stay empty.
- `APP_MAINTENANCE_DRIVER`/`_STORE` are env-driven.
- `/caddy/ask` exists for a proxy that wants on-demand TLS.

## 2. Runtime contract the chart implements

### Roles

| Role | Command | Replicas | Probes | Needs |
| --- | --- | --- | --- | --- |
| `migrate` (Job, `pre-install`/`pre-upgrade` hook) | `php artisan konventix:migrate` then `permissions:sync` | 1, `backoffLimit` small | — | Postgres, **direct** (not through the pooler, B8) |
| `install` (Job, `post-install` hook, optional) | `konventix:install …` (B4) | 1 | — | Postgres, Redis |
| `web` | `php artisan octane:start --server=frankenphp --host=0.0.0.0 --port=8000 --workers=N --max-requests=M` | 2+, HPA on CPU | HTTP `/up` on 8000 | Postgres, Redis, storage |
| `horizon` | `php artisan horizon` | 1+ | exec `php artisan horizon:status` | Postgres, Redis, storage |
| `scheduler` | `php artisan konventix:schedule-work` | **exactly 1**, `Recreate` | process | Postgres, Redis, storage (backup temp) |
| `pulse` | `php artisan pulse:work` | 1 | process | Postgres, Redis |
| `reverb` | `php artisan reverb:start --host=0.0.0.0 --port=8080` | 1 (n with `REVERB_SCALING_ENABLED=true`) | HTTP `/up` on 8080 | Postgres, Redis |
| `ssr` (optional, B3) | `node bootstrap/ssr/ssr.mjs` | 1+ | TCP 13714 | — |

All roles: `terminationGracePeriodSeconds` ≥ the longest queue timeout
(Horizon) / Octane request timeout; `preStop` not needed — Horizon and
Octane handle SIGTERM. Scheduled work (every minute: `commerce:waiting-room-tick`,
`messaging:flush-held`, `health:schedule-check-heartbeat`, `game-ops:tick`,
`game-ops:reconcile`; every 5/15 minutes:
`horizon:snapshot`, `health:check`, `game-ops:resync`; the 15-minute sweeps
are offset so they never share a minute: `commerce:expire-carts` at
3/18/33/48, `commerce:expire-registration-orders` at 8/23/38/53,
`registration:expire-waitlist-offers` at 13/28/43/58, `commerce:remind-pickups`
(the day-before pickup reminder, due at 09:00 in each event's own zone) at
11/26/41/56, `resources:remind-row-seats` (the row-ticket seat reminders, seven
days and one day before the event at 09:00 in its own zone) at 6/21/36/51;
daily: dunning, retention, backups)
runs only in `scheduler`.

### Network

- **Ingress hosts**: every brand domain **plus** the operator admin host.
  Brands are database rows added at runtime, so the host list is either
  maintained in values (with cert-manager per host), a wildcard, or an
  on-demand-TLS proxy using `/caddy/ask` — decision D3.
- The proxy must forward `Host` unmodified and set `X-Forwarded-Proto`,
  `X-Forwarded-Host`, `X-Forwarded-For`; `TRUSTED_PROXIES` is set explicitly
  from values (`app.trustedProxies`), never left on the application's RFC 1918
  default — a pod CIDR falls inside `10.0.0.0/8`, so that default trusts every
  pod in the cluster to say which brand a request is for and which host signed
  URLs are built against (#258). Since chart 0.10.5 `app.trustedProxies` is
  required: the chart refuses to render without it, and there is no `*`
  default. The waiting room's network ceiling and the webhook throttle both
  count by the address this list lets `X-Forwarded-For` name (#133, #178).
  The list alone is not enough: a source NAT in front of the ingress (a load
  balancer without proxy protocol, `externalTrafficPolicy: Cluster`) makes
  the whole audience one address and one ceiling of 200. Before a sale,
  check that the ingress access log (or a logged `$request->ip()`) shows
  real client addresses, and that the sale dashboard's refused-by-`ip` line
  stays flat during a smoke test through the public host.
- **The value is the cluster's pod network, and it is not sufficient on its
  own.** On the dev cluster (RKE2) that network is `10.42.0.0/16` — each node
  carries a `/24` out of it (`kubectl get nodes -o
  jsonpath='{.items[*].spec.podCIDR}'`, 2026-09-09) — and the ingress
  controller's own pods sit inside it on addresses that change with every
  reschedule (`10.42.4.155`, `10.42.2.191` the same day). There is therefore no
  ingress-only CIDR to name, and narrowing further by address is not possible.
  What makes the ingress the sole caller is a NetworkPolicy in front of the web
  Service: konventix-helm draft !10 adds the `networkPolicy` option with an
  `ingressControllerNamespaceSelector`, and the two belong together — the CIDR
  decides who is *believed*, the NetworkPolicy decides who can *ask*.
- `SESSION_SECURE_COOKIE` belongs in the ConfigMap set to `"true"` (chart knob
  `session.secureCookie`). The application defaults it to on for every `APP_ENV`
  but `local` and `testing`, so a deployment inherits the right value today;
  writing it down keeps the flag a deployment's decision rather than something
  re-derived from a forwarded header (#258).
- Websocket path (B2) on every host → `reverb` Service; long idle timeouts
  (`proxy-read-timeout` ≥ 3600 s).
- Upload size: media accepts 10 MB → `proxy-body-size` ≥ 12m.
- **GameOps webhooks** (`/api/game-ops/webhooks/spawnpoint`,
  `/api/game-ops/webhooks/tmt2/{session}`): Spawnpoint and TMT2 post either
  to a public brand host (through the ingress, nothing to do) or to the
  in-cluster Service
  (`http://<release>-web.<namespace>.svc.cluster.local:8000/api/game-ops/webhooks/...`);
  for the latter, with the NetworkPolicy on, list their namespaces in
  `networkPolicy.extraIngress` (chart, from 0.20.0): Spawnpoint's release
  namespace (`spawnpoint`, dev `spawnpoint-dev`) and TMT2's (`tmt2`, dev
  `tmt2-dev`) — not the game servers' `cs2`/`cs2-dev`. The other
  direction, Konventix to Spawnpoint, goes through the internal ingress
  (`spawnpoint-api[-dev].example.org`); with the egress policy on, that
  needs an egress rule for the ingress controller or `10.0.0.0/8` (the chart
  adds none by default).
- Internal Services: `web:8000`, `reverb:8080`, `ssr:13714`.
- `/up` and `/health-json` are not exposed publicly by default. `/metrics`
  (ADR-0059) answers the same secret as a bearer token and is scraped by
  the chart's `VMScrapeConfig` against `web:8000` as one static target; the
  NetworkPolicy must admit the monitoring namespace to port 8000.
  Dashboards and rules ship from `contrib/observability/` as
  `GrafanaDashboard` and `VMRule` CRs, gated by `monitoring.enabled`.

### Volumes

| Mount | Kind | Roles |
| --- | --- | --- |
| `storage/framework`, `storage/logs`, `/tmp`, XDG dirs, `bootstrap/cache` (see B1) | emptyDir | all |
| `storage/app/backup-temp` | emptyDir | scheduler |
| `storage/app` (local-disk mode only) | PVC **ReadWriteMany** | web, horizon, scheduler |

Sessions and cache live in Redis; nothing else is stateful in a pod.

### Environment (ConfigMap, non-secret)

`APP_NAME APP_ENV=production APP_DEBUG=false APP_URL APP_VERSION APP_LOCALE
ENVIRONMENT_RIBBON ENVIRONMENT_RIBBON_LABEL ENVIRONMENT_RIBBON_COLOR
APP_FALLBACK_LOCALE LOG_CHANNEL=stderr LOG_LEVEL LOG_STDERR_FORMATTER
TRUSTED_PROXIES SESSION_SECURE_COOKIE APP_MAINTENANCE_DRIVER=cache APP_MAINTENANCE_STORE=persistent
OCTANE_SERVER=frankenphp DB_CONNECTION=pgsql DB_SSLMODE AUTO_MIGRATE
SESSION_DRIVER=redis SESSION_LIFETIME CACHE_STORE=redis QUEUE_CONNECTION=redis
PULSE_INGEST_DRIVER=redis PENNANT_STORE=database REDIS_CLIENT=phpredis
REDIS_HOST REDIS_PORT REDIS_DB=0 REDIS_CACHE_DB=1 REDIS_WAITING_ROOM_DB=2
BROADCAST_CONNECTION=reverb REVERB_APP_PROVIDER=brands REVERB_HOST
REVERB_PORT=8080 REVERB_SCHEME=http REVERB_SERVER_PATH REVERB_SCALING_ENABLED
REVERB_APP_MAX_CONNECTIONS MEDIA_DISK INVOICES_DISK EXPORTS_DISK
FILESYSTEM_DISK AWS_DEFAULT_REGION AWS_ENDPOINT AWS_USE_PATH_STYLE_ENDPOINT
AWS_MEDIA_BUCKET AWS_MEDIA_URL AWS_MEDIA_PUBLIC_DIRECT AWS_INVOICES_BUCKET
AWS_EXPORTS_BUCKET MAIL_MAILER MAIL_HOST MAIL_PORT MAIL_SCHEME
MAIL_FROM_ADDRESS MAIL_FROM_NAME MAIL_ALLOWLIST MAIL_TAG_SUBJECTS HORIZON_PATH
MAIL_BOUNCE_ADDRESS MAIL_BOUNCE_VERP MAIL_BOUNCE_IMAP_HOST MAIL_BOUNCE_IMAP_PORT
MAIL_BOUNCE_IMAP_ENCRYPTION MAIL_BOUNCE_IMAP_USERNAME MAIL_BOUNCE_IMAP_FOLDER
PULSE_PATH HEALTH_TO_ADDRESS
BACKUP_DESTINATION_DISK BACKUP_NOTIFICATION_EMAIL SENTRY_ENVIRONMENT
SENTRY_RELEASE SENTRY_TRACES_SAMPLE_RATE VAPID_SUBJECT INERTIA_SSR_ENABLED
INERTIA_SSR_URL`

Optional, through `extraEnv` (unset means the application's default; see
`docs/operations.md` "Waiting room caps" and "Webhook throttle"):
`WAITING_ROOM_CLIENT_CAP WAITING_ROOM_IP_CAP COMMERCE_WEBHOOK_RATE_LIMIT`

**New in 0.24.0.** Unset, each keeps the default below; the chart emits one
only when its value is set (`redis.instances.*`, `pageCache.*`,
`queryLogging.*`, `pulse.*`), the rest go through `extraEnv`.

| Variable | Default | Meaning |
| --- | --- | --- |
| `REDIS_CACHE_HOST/PORT/URL`, `REDIS_WAITING_ROOM_HOST/PORT/URL`, `REDIS_METRICS_HOST/PORT/URL` | `REDIS_HOST`/`REDIS_PORT`/`REDIS_URL` | own instance per connection (B6); an own host drops the shared `REDIS_URL` |
| `REDIS_METRICS_DB` | `REDIS_DB` | the metrics connection's database |
| `REDIS_PERSISTENT_DB` | `3` | the `persistent` store's database on the `default` server |
| `REDIS_CONNECT_TIMEOUT` / `REDIS_READ_TIMEOUT` | `2` / `5` (s) | per connection; the read timeout must exceed any blocking command |
| `CACHE_LIMITER_STORE` | `CACHE_STORE` | the rate limiter's store; `redis` (evictable) in a deployment |
| `CACHE_BRAND_STORE` | `CACHE_STORE` | the brand data cache and the guest page cache; `redis` in a deployment |
| `CACHE_PERSISTENT_STORE` | `persistent` | the store for what must not be evicted |
| `CACHE_PERSISTENT_PREFIX` | `<app-name>-persistent-` | that store's key prefix |
| `PAGE_CACHE_ENABLED` | `true` | guest page cache; `false` is the instant rollback (`page-cache:clear {brand?}` empties it without one) |
| `PAGE_CACHE_TTL` | `60` (s) | guest page cache lifetime |
| `DB_SLOW_QUERY_MS` | `0` (off) | log `db.slow_query` above this; production sets `250` |
| `DB_SLOW_REQUEST_QUERIES_MS` | `1000` | log `db.slow_request_queries` once per request/job whose queries add up to more, while slow-query logging is on |
| `DB_LOG_LAZY_LOADING` | `false` | production logs `db.lazy_load` instead of loading silently |
| `PULSE_SLOW_QUERIES_THRESHOLD`, `PULSE_SLOW_REQUESTS_THRESHOLD`, `PULSE_SLOW_JOBS_THRESHOLD` | `1000` (ms) | Pulse recorder thresholds |
| `PULSE_CACHE_SAMPLE_RATE` | `PULSE_CACHE_INTERACTIONS_SAMPLE_RATE`, else `1` | share of cache interactions Pulse records |
| `COMMERCE_PSP_CONNECT_TIMEOUT` / `COMMERCE_PSP_TIMEOUT` / `COMMERCE_PSP_RETRIES` | `5` / `15` (s) / `1` | Stripe, Mollie and Unzer calls; a zero timeout means the default; Unzer never retries |
| `KONVENTIX_RUNTIME_CACHES` | `false` | rollback for one release: the entrypoint compiles views and the event map at start again instead of using the image-built ones (B1) |

**New in 0.30.0** (#533, ADR-0082): the chart emits these from
`social.providers.<provider>.{signup,login,link}`; the console overrides them.

| Variable | Default | Meaning |
| --- | --- | --- |
| `SOCIAL_STEAM_SIGNUP`, `SOCIAL_STEAM_LOGIN`, `SOCIAL_STEAM_LINK` | `true` | whether Steam may create accounts, log in, be linked |
| `SOCIAL_DISCORD_SIGNUP`, `SOCIAL_DISCORD_LOGIN`, `SOCIAL_DISCORD_LINK` | `false` | the same for Discord; Discord is offered nowhere without `DISCORD_CLIENT_ID`/`DISCORD_CLIENT_SECRET` |

**New in 0.30.0 (#534, console sign-in through OIDC).** Each emitted only
when its value is set (`consoleOidc.*`); unset keeps the default.

| Variable | Default | Meaning |
| --- | --- | --- |
| `CONSOLE_OIDC_ENABLED` | `false` | console sign-in through OIDC |
| `CONSOLE_OIDC_ISSUER` | — | issuer URL (https); discovery at `<issuer>/.well-known/openid-configuration` |
| `CONSOLE_OIDC_CLIENT_ID` | — | the console's client id at the provider |
| `CONSOLE_OIDC_SCOPES` | `openid profile email groups` | requested scopes (`openid` is always added) |
| `CONSOLE_OIDC_BUTTON_LABEL` | `Single Sign-On` | "Mit <label> einloggen" |
| `CONSOLE_OIDC_GROUPS_CLAIM` | `groups` | the claim the group -> role mapping reads |
| `CONSOLE_OIDC_ENFORCE` | `false` | SSO only on the console host |
| `CONSOLE_OIDC_BREAK_GLASS_EMAILS` | `install.adminEmail` (chart) | comma-separated; configuration only; empty list with SSO only = the CLI is the only way back |

Every PHP role must reach the image entrypoint (B1: `args:`, never
`command:`). The one exception is the migrate Job behind a pooler, whose
shell wrapper calls the entrypoint by path after swapping in the direct host
(B8).

`APP_ENV` is the one switch for "is this production" (ADR-0053): anything
but the literal `production` — a staging instance, a typo, a value the chart
forgot — wears the environment ribbon, runs strict models and holds mail
back to `MAIL_ALLOWLIST` (addresses, `@domain` suffixes, or `*` behind a
mailcatcher; empty sends nothing). A non-production values file is not
complete without that list.

The bounce mailbox (#562, ADR-0084) is optional and off while address, IMAP host, username and password are not all set; each `MAIL_BOUNCE_*` is rendered only when set (`konventix.optionalEnv`), so the application defaults (VERP on, port 993, `ssl`, folder `INBOX`) apply otherwise. Values `mail.bounces.address`, `.verp`, `.imap.host|port|encryption|username|folder`.

### Secrets (OpenBao → ESO → `Secret`, referenced by name)

| Secret (values key) | Keys | Notes |
| --- | --- | --- |
| `app` | `APP_KEY`, `APP_PREVIOUS_KEYS`, `HEALTH_ENDPOINT_SECRET`, `BACKUP_ARCHIVE_PASSWORD` | `APP_KEY` generated once, never by the chart (B12) |
| `database` | CNPG `<cluster>-app`: `username password dbname host port uri`, plus `direct_host` when `host` names a pooler (key name from `database.directHostKey`) | mapped to `DB_HOST DB_PORT DB_DATABASE DB_USERNAME DB_PASSWORD` via `secretKeyRef`, or `uri` → `DB_URL` (append `?sslmode=verify-full&sslrootcert=…` with the CNPG CA mounted) |
| `redis` | `REDIS_PASSWORD` (`REDIS_USERNAME` for ACL users) | one credential for every instance (B6) |
| `storage` | `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY` (+ per-purpose `AWS_MEDIA_*`, `AWS_INVOICES_*`, `AWS_EXPORTS_*` overrides) | |
| `mail` | `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_BOUNCE_IMAP_PASSWORD` | operator fallback transport and its bounce mailbox (optional, #562); brand transports and brand bounce mailboxes are DB rows |
| `payments` | `STRIPE_SECRET`, `STRIPE_WEBHOOK_SECRET` | this instance's own Stripe account (ADR-0058); overridable in the console; Mollie/Unzer keys are brand data |
| `push` | `VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY` | generated once with `messaging:vapid-keys`; rotation invalidates subscriptions |
| `social` | `STEAM_API_KEY`, `DISCORD_CLIENT_ID`, `DISCORD_CLIENT_SECRET`, `CONSOLE_OIDC_CLIENT_SECRET` | all optional; Discord sign-in needs the pair (here or in the console, where only the client secret is stored encrypted, #533); the console OIDC client secret (#534) |
| `sentry` | `SENTRY_LARAVEL_DSN` | optional |
| `reverb` | `REVERB_APP_ID/KEY/SECRET` | only for the `config` provider; empty with `brands` |

Chart shape: `secrets.<group>.existingSecret: <name>`; with
`externalSecrets.enabled=true` the chart renders one `ExternalSecret` per
group from `externalSecrets.storeRef` and `secrets.<group>.baoPath`
(OpenBao KV v2; ESO's `vault` provider is OpenBao-compatible).

#### Stripe credentials per environment

The `payments` group is **this instance's own Stripe account** (ADR-0058):
Konventix is not a marketplace, it settles into one Stripe account per
instance — the operator's — and every Checkout Session, refund and
reconciliation call is made on it. There is no Connect platform account, no
connected account and no `Stripe-Account` header; several sellers means
several Konventix instances (ADR-0001).

Both values may also be entered in the operator console, under **Settlement
accounts → Stripe account**, where they are stored `APP_KEY`-encrypted in an
operator-level row. **The decision is made per value, not once for the pair:
each of the two — the secret key and the signing secret — is taken from the
row if the row carries it, and from the environment otherwise.** A row holding
only a secret key therefore still takes its signing secret from
`STRIPE_WEBHOOK_SECRET`. The resolution lives in exactly one place
(`Konventix\Commerce\Settlement\Stripe\StripeCredentials`).
Both stay supported permanently: the environment is what a fresh deployment
sets before anyone has logged in, the row is what an operator rotates
without a redeploy.

**Both values are required before Stripe is offered to a payer at all.** A
secret key with no signing secret would take money through a webhook nothing
can verify (ADR-0039 point 2), so a brand's Stripe button stays away until the
pair is complete, and the console names whichever half is missing. Refunds and
the reconciliation sweep need only the secret key and keep working meanwhile.
A restricted key (`rk_test_` / `rk_live_`) is accepted for `STRIPE_SECRET`
beside a standard `sk_` one.

- **`STRIPE_SECRET`** is the operator Stripe account's standard secret key,
  from the dashboard under **Developers → API keys**. One account, two
  keys: use the sandbox key for development and staging and the live key
  for production (#146) — an environment holding the wrong one settles real
  money against test data, or the reverse. A `sk_live_` key on a
  non-production instance is called out in the console (ADR-0053).
- **`STRIPE_WEBHOOK_SECRET`** is not found next to it. It belongs to one
  webhook endpoint, created under **Developers → Webhooks** with the
  endpoint URL `https://<any host of the instance>/api/commerce/webhooks/stripe`.
  It is an ordinary endpoint on the account: **do not** enable "Listen to
  events on connected accounts" — nothing this instance does happens on a
  connected account. Subscribe it to exactly seven events:
  `checkout.session.completed`, `checkout.session.async_payment_succeeded`,
  `checkout.session.async_payment_failed`, `checkout.session.expired`,
  `charge.dispute.created`, `charge.dispute.closed`, `charge.refunded`
  (`Konventix\Commerce\Settlement\Stripe\StripeWebhookEvents` is the source
  of truth for that list). The endpoint's detail page then shows a
  **Signing secret** behind a *Reveal* — that `whsec_…` is this
  environment's `STRIPE_WEBHOOK_SECRET`.

The signing secret is per endpoint, so **every environment needs its own
endpoint and carries its own secret**; pointing two environments at one
endpoint sends each one the other's events. The settlement console's Stripe
card shows the endpoint URL and the event list for the instance you are
looking at, and says whether each value is set, which mode the key is in
(`sk_live_`/`sk_test_`) and its last four characters — never the values
themselves. Local development creates no endpoint at all: `stripe listen`
tunnels the same events outbound and prints its own signing secret, see
[Stripe webhooks in local development](../README.md#stripe-webhooks-in-local-development).

Brands do not hold Stripe keys. A brand's Stripe `SettlementAccount` row is
the flag that says the brand sells through this account; every payment
carries `konventix_brand_id`, `konventix_brand_name` and
`konventix_operator_id` as metadata on the Checkout Session and the
PaymentIntent, so the dashboard and the Stripe exports can be split per
brand without a second account.

## 3. External services and what the chart assumes of them

| Service | Requirement |
| --- | --- |
| PostgreSQL | CloudNativePG `Cluster`; **PostgreSQL ≥ 15** (`UNIQUE NULLS NOT DISTINCT`); the app role owns the database so it can `CREATE EXTENSION btree_gist` (trusted extension, needed for ADR-0020 exclusion constraints); `pg_stat_statements` created by operations (CNPG `Database` `extensions`, B8); a CNPG `Pooler` is supported in session mode or **transaction** mode — the app keeps no session state and disables named server-side prepares (`DB_PGSQL_DISABLE_PREPARES`, default on), so `max_prepared_statements` is not required (B8) — and then the secret carries `direct_host` for the migrate Job |
| Redis / Valkey | 7+, each instance a **standalone endpoint** (B6), AUTH with one shared credential; `default` (+ `persistent` DB) and `waiting-room` instances `noeviction` with AOF; the `cache` instance may run `allkeys-lru` without persistence; the `metrics` instance `noeviction`; a single shared instance must be `noeviction`; the ACL user this application connects as needs `+@scripting` (promphp's registry, `config/prometheus.php` → `metrics` connection, writes through `EVAL`) and a key pattern covering `konventix:metrics:*` — that connection carries no `OPT_PREFIX`, so the app's own key-prefix pattern does not cover it |
| Object storage | S3-compatible (Hetzner Object Storage, Garage): public bucket for media (anonymous read; `AWS_MEDIA_PUBLIC_DIRECT=true` only when verified), private bucket for invoices + exports (Object Lock/versioning where the provider offers it, ADR-0043 point 8), a **separate** backup destination if spatie backups stay on |
| SMTP | operator fallback relay (`MAIL_*`) |
| IMAP | the operator's bounce mailbox (optional, #562); with egress policies on, allow its host on 993 (or 143 for STARTTLS) |
| OpenBao + ESO | KV v2 mount, a `ClusterSecretStore`/`SecretStore` with the `vault` provider, Kubernetes auth for the chart's ServiceAccount or a token |
| Ingress | websocket-capable controller, cert-manager (or on-demand TLS via `/caddy/ask`), forwarded headers as above |
| Optional | Sentry (self-hosted or DPA, `send_default_pii=false`), Stripe webhooks reaching the brand host, an external monitor for `/health-json` |

## 4. Decisions needed

| # | Question | Recommendation |
| --- | --- | --- |
| D1 | Inertia SSR in production? | Off for the first release (`INERTIA_SSR_ENABLED=false`); add the `ssr` role when a page needs it |
| D2 | Redis: standalone-only, or move DB split to key prefixes? | Standalone with an operator-managed replica now; prefix refactor only if Cluster becomes a requirement. *Since 0.24.0:* standalone per instance — cache, waiting room and metrics may each get their own, only the cache instance evicts (B6) |
| D3 | Ingress hosts: values list / wildcard / on-demand-TLS proxy? | Values list + cert-manager for release (adding a brand domain = a values change); revisit with Caddy + `/caddy/ask` when domains churn |
| D4 | Backups: CNPG for DB + spatie for files, or CNPG only? | CNPG for the database; spatie for `storage/` only when local disks are used, otherwise off (object storage has its own durability story) |
| D5 | Default storage: S3 or RWX PVC? | S3 default; local-disk mode supported behind `storage.local.enabled` with a documented RWX requirement |
| D6 | Secrets: chart-rendered `ExternalSecret`s or pre-created `Secret`s only? | Both: `existingSecret` always works; `externalSecrets.enabled` renders them for OpenBao |
| D7 | Where does the Dockerfile live? | In the konventix repo, built by its CI; the chart pins `image.repository`/`tag` |
| D8 | Migrations: hook Job with expand/contract, or maintenance window? | Hook Job + expand/contract policy; maintenance-mode toggle in values as the escape hatch |

## 5. What can start now in `konventix-helm`

Chart skeleton, templates, `values.schema.json`, `helm lint`/`helm template`
tests and the ESO/CNPG wiring do not depend on B1–B5 and can be built against
a placeholder image. End-to-end verification (install → bootstrap → log in on
the admin host → brand host renders) needs B1, B2 and B4.
