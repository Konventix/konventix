# Development

Working on Konventix locally: the Docker stack and its traps, object storage, the dev web
server, Stripe webhooks, load tests, tests and code conventions. The short version is in the
[README](../README.md#getting-started).

## First run on the Docker stack

The order in the README matters for two reasons.

**Copy `.env` before the first `sail up`.** `compose.yaml` feeds `${DB_USERNAME}` and
`${DB_DATABASE}` to the pgsql container, and Postgres reads them only during its first
`initdb`. Start the stack without a `.env` and the cluster initialises as the default
`postgres` role; every later boot logs `Skipping initialization` and ignores the right
credentials. Migrations then fail with `SQLSTATE[08006] … role "konventix" does not exist`,
which looks like a connection fault but is a mis-seeded volume. Recovery:
`docker compose down && docker volume rm konventix_sail-pgsql`, then start over (the volume
is named after the checkout directory). `composer setup` is what *creates* `.env`, so it
does not help here, and on Docker it needs the containers up already.

**`APP_URL` carries the port, not just the host.** `APP_PORT` only remaps the port compose
publishes on the host. `APP_URL` is what the application builds absolute URLs from when there
is no request to read one off: every link in a mail a queue worker renders, and every brand's
public origin (`Konventix\Platform\Brands\BrandUrl`, #225). With `APP_PORT=8080` you need
`APP_URL=http://localhost:8080`, or console "view on the site" links and queued mail point at
port 80. Behind a TLS-terminating proxy the same variable makes those links `https://`.

`*.localhost` resolves to the loopback address in current browsers, so the seeded hosts
(`admin.localhost`, `sxlan.localhost`, `demo.localhost`, …) need no hosts-file entries.

Native development without Docker (Herd or a local PHP): `composer setup` installs, creates
`.env` and the key, migrates and builds; `composer dev` runs the server, queue and Vite.

## Mail

Mail goes to Mailpit, not out: its inbox is at <http://localhost:8025>. A send leaves the
`messaging` queue only once the `queue` container (Horizon) is up, so check that first when
the inbox stays empty. Off production, `MAIL_ALLOWLIST` decides which recipients are let
through at all; `.env.example` sets `"*"`, and an empty value withholds every mail without an
error (the trace is `Mail withheld off production` in the log).

## Object storage

Object storage (ADR-0043) is opt-in in the application, not in the stack: the `garage`
container starts with everything else, but media and invoices stay on local disks until you
point the disks at it.

```bash
# .env: the Garage disk block from .env.example (MEDIA_DISK=media_s3, …)
./vendor/bin/sail up -d
./vendor/bin/sail artisan storage:garage-init   # buckets, grants, website access; idempotent
./vendor/bin/sail artisan storage:doctor        # probes every configured disk
./vendor/bin/sail artisan storage:migrate       # moves existing files, verifying each copy
```

Garage applies its own layout and creates the first key and bucket at boot; the init command
adds the second bucket and the anonymous read access Garage offers only through website mode.

## The dev web server watches files

The web role runs `octane:start --server=frankenphp … --watch`, so saving a PHP file reloads
the workers. Every entry of the `watch` list in `config/octane.php` becomes its own FrankenPHP
watcher session, which is why the list is seven short entries with no recursive globs: with
more, FrankenPHP's watcher died of `std::bad_alloc` many times a minute (#195). Edits confined
to `app-modules` can still cost an occasional abort; the workers are back within a second.

Nothing outside `app`, `app-modules`, `bootstrap/app.php`, `bootstrap/providers.php`,
`config`, `routes` and `.env` reloads a worker. After any other change run
`./vendor/bin/sail artisan octane:reload`, or `./vendor/bin/sail restart laravel.test` for the
queue, scheduler and reverb roles. When the browser disagrees with a passing test, suspect a
stale worker first.

To switch watching off, **delete** `--watch` from `SUPERVISOR_PHP_COMMAND` in `compose.yaml`
and recreate the container (`./vendor/bin/sail up -d laravel.test`). There is no `--no-watch`;
passing it makes the command exit and supervisord restart it in a loop. A crash shows in
`docker exec konventix-laravel.test-1 tail -f /var/log/supervisor/supervisord.log` as
`exited: php (exit status 134; not expected)`.

`compose.yaml` defines no compose profiles on purpose: `vendor/bin/sail` cannot pass
`--profile`, so everything in the file starts on `sail up`. To make a service optional, use a
second compose file and `SAIL_FILES=compose.extra.yaml`.

## Demo data

| Command | Seeds |
| --- | --- |
| `konventix:seed --default` | three demo brands (a LAN party and two trade fairs) with events, people, tickets and every module's data, plus the dev operator and `admin@konventix.test` / `password` |
| `konventix:seed --default --fresh` | the same on a wiped, re-migrated database |
| `konventix:seed --showcase` | the showcase brand **Konventix Demo** (`--host=`, default `demo.localhost`): one event per lifecycle stage and log-in personas. Additive and safe on an instance with real data; refuses on production |
| `konventix:seed --showcase --reset` | removes the showcase brand with everything that belongs to it, then seeds it again (D-DEMO-07); without a demo brand, the same as `--showcase` |
| `konventix:seed --rush` | the load-test brand, see below |
| `konventix:seed` | asks for the dimensions interactively |

Everything is written through the production Actions, so demo data comes out of the same code
paths a real event uses. Seed code lives in `database/seeders/Demo/`; the command is the
composition root and the only place that may combine modules.

The showcase refuses while a scheduler runs on the instance (D-DEMO-08): the seed writes its
past events under a travelled clock, and a scheduler working on the real one closes their
windows in the middle of the run. Locally, that is Sail's `scheduler` container (`composer dev`
starts none): stop it for the run (`vendor/bin/sail stop scheduler`, afterwards
`vendor/bin/sail up -d scheduler`), or pass `--ignore-scheduler` if you know why it is safe. On
a cluster, pause the scheduler role for the run:

```bash
kubectl -n <namespace> scale deploy konventix-scheduler --replicas=0
kubectl -n <namespace> exec deploy/konventix-web -c web -- php artisan konventix:seed --showcase --reset --host=demo.staging.sxlan.de
kubectl -n <namespace> scale deploy konventix-scheduler --replicas=1
```

`--reset` starts the showcase over, for a demo brand the orga members have practised on or a
run that stopped half way. It finds what belongs to the showcase from the schema
(`database/seeders/Demo/Showcase/ShowcasePurge.php`): the `demo` brand and the accounts at
`@demo.konventix.invalid`, then every row whose ULID columns reference one of them or a row
found before, to a fixpoint. It deletes those rows in one transaction, the brand's media and
the showcase accounts' export archives with them, and prints the rows per table. Accounts
outside the showcase stay, but lose what they had on the demo brand; the summary names those
who held a role there, so they can be given it again on the new brand. When a showcase row is
shared with another brand or an operator setting, it stops and names the table instead.

## Stripe webhooks

Webhooks are the only source of settlement truth (ADR-0039). Mollie and Unzer build their
webhook URLs from `app.url`, which they cannot reach on a local stack, so they stay out of
local walkthroughs. Stripe can: `stripe listen` opens an outbound connection and replays the
events over it.

```bash
stripe login                    # once per host
./contrib/stripe-listen.sh      # forwards to POST /api/commerce/webhooks/stripe
./contrib/stripe-listen.sh --secret   # only print the webhook signing secret
```

The script checks for the Stripe CLI and a login, reads `APP_PORT` from `.env` and listens for
the events `StripeWebhookController` handles. Konventix settles into one Stripe account per
instance without connected accounts (ADR-0058).

The keys come from `STRIPE_SECRET` and `STRIPE_WEBHOOK_SECRET`, or, winning over them per
value, from the pair entered in the console under **Settlement accounts → Stripe account**.
If you used that card, the `whsec_` the tunnel prints belongs there too, or every forwarded
event fails its signature check with a 400 while `.env` looks right; **Clear keys** hands the
environment back. Run `sail artisan config:clear` if an old secret is cached. Deployed
instances need a real webhook endpoint instead: see
[Stripe credentials per environment](helm-chart-requirements.md#stripe-credentials-per-environment).

## Load testing the rush

The rush from ADR-0047 point 6 (arrivals that log in, queue, register, buy a shirt and check
out against the seeded rush brand) is `tests/Load/ticket-rush.js`:

```bash
./vendor/bin/sail artisan konventix:seed --rush
docker compose run --rm k6 run /scripts/ticket-rush.js
```

Grafana at <http://localhost:3000> (no login) opens on the "Ticket rush (k6)" dashboard; a 429
band in "Throughput by response status" means the waiting room or the per-IP cap is refusing
arrivals, a 5xx band means the app is failing. Metrics reach Prometheus
(<http://localhost:9091>, a sink only) through k6's remote write; `-e K6_OUT=` skips it.
`tests/Load/results/summary.json` is what `tests/Load/RushResultTest.php` asserts against.

The default profile is 40 virtual users × 25 sequential arrivals, because 1,000 simultaneous
connections collapse the dev container; `VUS=1000 ARRIVALS_PER_VU=1 docker compose run --rm -e
VUS -e ARRIVALS_PER_VU k6 run /scripts/ticket-rush.js` runs the all-at-once profile. Edit the
provisioned dashboard live if it helps, then export it back into `contrib/grafana/`.

### Against the production image

The dev stack is the wrong thing to measure. `compose.prod-local.yaml` runs every role from
the image CI builds, in its own compose project with its own volumes:

```bash
docker build -t konventix:local .
docker compose -p konventix-prod -f compose.prod-local.yaml up -d
docker compose -p konventix-prod -f compose.prod-local.yaml run --rm k6 run /scripts/ticket-rush.js
docker compose -p konventix-prod -f compose.prod-local.yaml run --rm \
    --entrypoint php seed artisan test --group=load tests/Load/RushResultTest.php
```

`up` runs `konventix:migrate` and `konventix:install` once, the way the chart's hooks do,
seeds the rush fixture and starts web, Horizon, scheduler, Pulse and Reverb; k6 defaults to
the full profile there, the app answers on <http://localhost:8000>. Two things differ from a
real deployment, both explained in the file's header: `APP_ENV=local`, because the `null`
settlement provider offers a hosted checkout only outside production, and the fixture is
seeded by the Sail image, because seeders need faker, which the artifact leaves out. The
result test asserts zero 5xx, a quota consumed exactly to 300, stock never past 200, and no
more orders than admitted arrivals.

## Tests

Tests run against PostgreSQL, in a separate `testing` database on the same server:
`phpunit.xml` overrides only `DB_DATABASE`, and Sail's `create-testing-database.sql` creates it
during `initdb`. Module tests live in the module's own `tests/` directory (test suite
`Modules`). Run one file or module with `sail artisan test --compact <path>`, the changed
area with `sail composer verify`; the full parallel suite is the pipeline's job. Never run two
test processes at once: they share the database (`.ai/rules/tests.md`).

## Browser tests

`tests/Browser` drives a real Chromium through [Pest's browser plugin](https://pestphp.com/docs/browser-testing)
(`pestphp/pest-plugin-browser`, Playwright underneath, #754). It holds a smoke test that opens every
operator console screen and every public and account screen of both demo brands, and about a dozen
short flows that click the way a person does: buy and pay, refund in the console, pick a seat,
check a guest in at the console desk, change a role, register for an event, check in from "my
tournaments", read and archive a notification, sign in and out, take a line out of the cart and put
it back. The suite is not in `phpunit.xml`, so `composer test`, `composer verify` and the `test:php`
shards never run it.

**One-time setup** (the packages are dev dependencies, so `composer install` and `npm ci` bring
them): `npx playwright install chromium`. On Linux or WSL the browser also needs system libraries:
`sudo npx playwright install-deps chromium` (apt). The app's assets must be built, and the pages are
server-rendered in production, so build the SSR bundle and start its process to test what a visitor
gets:

```bash
npm run build:ssr
php artisan inertia:start-ssr &     # optional locally; test:browser starts it in CI
php artisan test --compact tests/Browser
php artisan test --compact tests/Browser/CartTest.php   # one file
php artisan test tests/Browser --headed                  # watch it (not with --parallel)
```

The plugin serves the application inside the test process and points Chromium at it, so a test
shares its database transaction with the pages it opens: `actingAs()`, factories and
`seedDemoDataOncePerFileForTest()` work as in any feature test. Brands are told apart by the Host
header, so `tests/Browser/Helpers.php` opens pages under the seeded host
(`browserUrl('/shop', 'sxlan.localhost')`; Chromium resolves `*.localhost` itself). Three traps:

- The server answers only while the test is waiting on the page. A `sleep()` freezes it; use the
  page's own waiting (`assertSee()` retries) and look at the database *after* the page has shown
  the result.
- Leave `browserOpen()` out of `beforeEach()`: the plugin connects after it. Build the page inside
  the test (or in a helper the test calls).
- The plugin's server process outlives the test run. Between runs, `pkill -f 'playwright run-server'`.

**The layout walk and the pages the smoke cannot reach** (#755). `tests/Browser/Walk.php` holds the page
lists the smoke test, the layout walk and the coverage guard share (the route table's pages for the
console and both brands, in route-name order), and `tests/Browser/WalkExtras.php` the screens no route
walk reaches: the signed-out ones, a login that ends at the second factor, the pay pages, expired
links, the console's refusals, the live hub. Each extra says how to get there (`prepare`: the URL and
who is signed in; `drive`: what to click) and which Inertia component it must answer with;
`ExtraPagesTest` opens each one test by test. `LayoutWalkTest` (group `walk`) walks all of it at three
sizes (#761): `phone` (iPhone 15, 390 x 844), `desktop-half` (960 x 1080) and `desktop-full`
(1920 x 1080), and writes `tests/Browser/Screenshots/<size>/report.json`, `index.html` (the
gallery: findings first, then every page's screenshot) and the screenshots. `WALK_SIZES=phone` (comma
separated) limits a run to some sizes. It is a report: it lists pages whose document scrolls
sideways (naming the elements that stick out), pages with a control under a fixed or sticky element
at the bottom of the page that scrolling cannot uncover (`obstructed`, naming both, with a picture of
the bottom), pages with no visible main landmark, and fails only if the walk breaks, opens too few
pages, or finds something not on `tests/Baselines/layout-walk-accepted.txt`. A page that is new and that
no walk opens fails `tests/Feature/BrowserCoverageTest.php` unless it is on
`tests/Baselines/browser-flow-pages.txt` with a reason. Run the walk with
`php artisan test tests/Browser/LayoutWalkTest.php` and open the gallery in a browser.

Line coverage of the component tests: `npm run test:js:coverage` (HTML report in `coverage/`, no
threshold; the `test:js:coverage` CI job keeps it for two weeks).

**In CI** the `test:browser` job runs the suite on develop and main (a merge request presses it by
hand). It is advisory for the first week (`allow_failure`, `.ai/rules/ci.md`). It installs Chromium
itself, starts the SSR process like `test:php`, and runs one process. The layout walk is the advisory
`test:browser:walk` matrix, one job per size (artifacts for two weeks), which `test:browser` leaves out.

**Reading a failure.** The message names the page and what it expected. A failed assertion also
writes a screenshot to `tests/Browser/Screenshots/<test name>.png`: in CI it is an artifact of the
job (one week), locally it is in that directory. Look at it first: an empty page is a JavaScript or
server error, the right page with the wrong text is an assertion that moved. The smoke test lists
every page with problems at once, with the JavaScript errors, console errors and failed script or
stylesheet loads it saw. The plugin records no traces or videos.

## Conventions

- `declare(strict_types=1)` in every PHP file (Pint, `pint.json`).
- PHPStan level 7 over `app/`, `app-modules/`, `bootstrap/`, `config/`, `database/`,
  `routes/`; `tests/` is out of scope.
- One spatie/laravel-data object per form or endpoint: validation rules, Inertia props and the
  generated TypeScript types (`resources/js/types/generated/`, `php artisan typescript:transform`).
  Never hand-write TS types for backend payloads.
- Business logic in Actions, with the `DB::transaction` inside the Action; reads in Query
  classes; controllers stay thin.
- `Model::shouldBeStrict()` is on outside production: fix N+1 queries instead of disabling it.
- Capabilities are enums (`src/Enums/Permission.php` per module); roles are brand-scoped data
  through spatie/laravel-permission with teams bound to the brand.
- Brand-owned models use `BelongsToBrand`; manual `where('brand_id', …)` scoping is forbidden.
  Every model has a ULID key.
- Module routes live in `routes/web/`, loaded only by the module's provider, so they cannot
  escape the `web` group or the module gate.
- TypeScript runs in `strict` mode. Wayfinder generates `resources/js/actions/` and
  `resources/js/routes/` (build output); run `php artisan wayfinder:generate --with-form` after
  moving a controller, and never hard-code URLs in the frontend.
- No palette or arbitrary colours in markup; use the design tokens
  ([theming](architecture/theming.md)).
- Formatting is not a judgement call: `composer lint` (Pint) and `npm run format` (Prettier)
  fix it, CI checks it, and Claude Code sessions run `contrib/hooks/format-on-edit.sh` after
  every edit.

The hard rules for agents and humans alike are in [CLAUDE_extra.md](../CLAUDE_extra.md) and the
path-scoped rules in `.ai/rules/`.
