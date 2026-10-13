# Ticket rush load test on dev (0.24.0, spec §8)

`ticket-rush.js` is one visitor per k6 VU: guest landing `/` → event page →
`/shop/<item>` through the waiting room → sign in → ticket form and submit
(lands in the cart) → add the shirt → cart → choose bank transfer → confirm →
**checkout start**. It runs in the `konventix` namespace as an indexed Job of
`ceil(VUs / 2500)` pods (`k8s/k6-job.yaml`), each pod one
`--execution-segment` of the same scenario, against the public dev host
through ingress-nginx-public.

**Nothing here may run without the operator's explicit go for the test
window.** `render.sh` only prints YAML; `kubectl apply` is the go.

## What the script does, and does not do

- **Executor `ramping-vus`**: the tiers are concurrent users, a journey lasts
  minutes (the queue is part of it); `RAMP_UP` (default 1m) sets the arrival
  rate, `HOLD` (default 20m) keeps them in the system. See the script header
  for why not `ramping-arrival-rate`.
- **Waiting room** exactly as the app does it: the gate's 302 to
  `/waiting-room?ticket=<handoff>` plus the signed `waiting_room_<brandId>`
  and `wr_client` cookies (kept in the VU's cookie jar), the holding page
  once, then `/waiting-room/status` every 5 s until `admitted`, continue at
  `redirectTo`. A 429 waits `Retry-After` (counted as `waiting_room_refused`,
  threshold 0). No `X-Forwarded-For`: each k6 pod is one client address,
  which is why the per-IP cap is raised for the window (below).
- **Sign-in** through the real form: `GET /login` for the session and
  `XSRF-TOKEN`, `POST /login` with `X-XSRF-TOKEN`; one account per VU,
  `loadtest+N@example.test`, numbered per shard so no two VUs share one
  (the login limiter is five a minute per account and address). Every
  journey starts with an empty cookie jar, so guest pages can come from the
  guest page cache (`X-Page-Cache: hit` is counted as `page_cache_hits`).
- **Checkout start** is `POST /cart/checkout` with the brand's
  **bank-transfer** account (ADR-0071): it places the order, writes a pending
  payment, issues the invoice and sends the instructions mail (to Mailpit) —
  **no PSP is called**. Stripe/Mollie/Unzer are never offered on the
  load-test brand because none is connected there. (On dev `APP_ENV=staging`,
  so the `null` provider is the honest `NullSettlementAdapter` that cannot
  host a checkout; `LocalHostedCheckoutAdapter` only exists in
  `local`/`testing`.)
- A sold-out ticket lands on the waitlist (`tickets_waitlisted`), a sold-out
  shirt is not added (`stock_sold_out`) — neither is an error. A
  `/policies-required` detour is read and agreed to like a buyer would
  (`consent_detours`; expected 0, `prepare` agrees to the unbound texts).
- Requests are full page loads (no `X-Inertia`), i.e. the heavier first-visit
  shape including SSR.
- Thresholds (spec §8): `server_errors count==0`, `http_req_failed rate<0.01`,
  `http_req_duration{step:landing|event_page} p(95)<300`,
  `http_req_duration{step:checkout_start} p(95)<2000`, `checks rate>0.99`.
  Safety net: a shard aborts itself when more than 10 % of requests fail
  after its first minute. Oversell is checked in the database afterwards.

## Before the window (once)

1. **App 0.24.0 + chart 0.24.0 on dev**, Mailpit as the mail sink (fleet,
   done 2026-10-12).
2. **Fixture** — in a web pod (the image has no Faker; the command writes
   everything through the modules' Actions):

   ```sh
   export KUBECONFIG=~/.kube/config
   K="kubectl --context default -n konventix"
   LOAD_TEST_PASSWORD=$(openssl rand -base64 24)   # keep it for step 3
   $K exec deploy/konventix-web -- env LOAD_TEST_PASSWORD="$LOAD_TEST_PASSWORD" \
     php artisan konventix:load-test prepare --brand=loadtest \
       --domain=loadtest.dev.konventix.de --users=10000 --admit-per-interval=250
   ```

   It creates (idempotently) the brand `loadtest` on
   `loadtest.dev.konventix.de` (covered by the `*.dev.konventix.de` ingress
   and certificate) with the waiting room on, 250 admissions per 5-second
   batch (3,000 a minute), the published event `loadtest-rush`, the ticket
   "Load test ticket" (instant settlement, 25.00 net, its own quota), the
   shop item `loadtest-shirt`, a bank-transfer account (example IBAN) and
   users `loadtest+1 … +10000@example.test`, members of the brand, with the
   inherited unbound texts agreed to. It prints the environment for
   `render.sh` — keep it:

   ```sh
   export BASE_URL=https://loadtest.dev.konventix.de EVENT_SLUG=loadtest-rush \
     EVENT_ID=<printed> TYPE_ID=<printed> PRODUCT_SLUG=loadtest-shirt USER_COUNT=10000
   ```

   The command refuses production (`app()->isProduction()`) and any brand
   whose slug does not start with `loadtest`.
3. **Password secret** for the k6 pods:

   ```sh
   $K create secret generic konventix-loadtest --from-literal=USER_PASSWORD="$LOAD_TEST_PASSWORD"
   $K label secret konventix-loadtest konventix.de/load-test=true
   ```

4. **Raise the waiting room's per-IP cap** (fleet-workloads,
   `apps/konventix-app/helmop.yaml`, under `spec.helm.values`, beside
   `roles:`). Each shard arrives from one pod address with up to 2,500 new
   tickets; the app default is 200 an hour:

   ```yaml
         # Load test window (konventix 0.24.0 Task 13): every k6 shard arrives
         # from one pod address with up to 2,500 new waiting-room tickets.
         # REVERT after the window — remove this block (app default 200/h).
         waitingRoom:
           ipCap: 20000
   ```

   Revert = delete those lines (empty `ipCap` keeps the app default). The
   value reaches `WAITING_ROOM_IP_CAP` in the `konventix` ConfigMap and rolls
   the pods; check with
   `$K get cm konventix -o jsonpath='{.data.WAITING_ROOM_IP_CAP}'`.

## Each tier: 1000 → 2500

Since 2026-10-13 (round 3, #454) the runs stop at 2500: 1000 and 2500
buyers are the scale the optimisation work targets, and 2500 already sells
out quota and stock (2000 each). 5000 and 10000 stay possible with the same
steps but are no longer part of a round.

Stop at the first tier that fails its criteria.

```sh
TIER=1000   # then 2500
# 1. Reset (deletes the load-test users' orders, invoices, payments, carts,
#    registrations and waitlist entries in the loadtest brand, sets quota and
#    stock, forgets the brand's waiting room incl. the per-IP counters).
$K exec deploy/konventix-web -- php artisan konventix:load-test reset --brand=loadtest --quota=2000 --stock=2000
$K exec deploy/konventix-web -- php artisan konventix:load-test report --brand=loadtest   # all zero

# 2. Render (prints YAML, applies nothing; shards start START_DELAY=120 s after rendering).
#    The public address does not hairpin from inside the cluster: pin the host
#    to the public ingress controller's ClusterIP (same ingress, same TLS).
export INGRESS_IP=$(kubectl --context local -n ingress-public get svc ingress-nginx-public-controller -o jsonpath='{.spec.clusterIP}')
tests/Load/k8s/render.sh "$TIER" > /tmp/loadtest-$TIER.yaml

# 3. GO (operator only): apply and watch.
$K apply -f /tmp/loadtest-$TIER.yaml
$K get pods -l konventix.de/load-test-tier=$TIER -w
$K logs -f -l konventix.de/load-test-tier=$TIER --max-log-requests=8 --prefix

# 4. Collect the shard summaries (after every pod is Completed).
$K logs -l konventix.de/load-test-tier=$TIER --max-log-requests=8 --tail=-1 \
  | sed -n 's/^K6_SUMMARY //p' \
  | jq -s --arg tier "$TIER" '{tier: $tier, shards: .,
      merged: {requests: (map(.requests.count) | add),
               httpReqFailedRate: ((map(.httpReqFailedRate * .requests.count) | add) / (map(.requests.count) | add)),
               serverErrors: (map(.serverErrors) | add),
               admitted: (map(.admitted) | add),
               checkoutsStarted: (map(.checkoutsStarted) | add),
               ticketsWaitlisted: (map(.ticketsWaitlisted) | add),
               stockSoldOut: (map(.stockSoldOut) | add),
               journeysAbandoned: (map(.journeysAbandoned) | add),
               p95MaxOfShards: (map(.steps | to_entries | map({key, value: .value.p95}) | from_entries) | reduce .[] as $s ({}; . as $acc | $s | to_entries | reduce .[] as $e ($acc; .[$e.key] = ([.[$e.key], $e.value] | max)))),
               passed: (map(.passed) | all)}}' \
  > tests/Load/results/2026-10-xx-$TIER.json
$K logs -l konventix.de/load-test-tier=$TIER --tail=-1 | grep K6_EXIT_CODE   # 0 = all thresholds held

# 5. Oversell check (exit code 1 when oversold).
$K exec deploy/konventix-web -- php artisan konventix:load-test report --brand=loadtest --json \
  > tests/Load/results/2026-10-xx-$TIER-stock.json

# 6. Clean up the tier's pods and the script.
$K delete job,configmap -l konventix.de/load-test=true
```

Replace `xx` with the day of the run. Percentiles cannot be merged exactly
from per-shard summaries; `p95MaxOfShards` is the worst shard's p95 per step,
a conservative bound (the shards run the same script on equal slices, so
they sit close together). Abort a running tier with
`$K delete job konventix-loadtest-$TIER` (pods stop, no retry —
`backoffLimit: 0`).

## What to capture per tier (spec §8)

Time range = the tier's window (from START_AT to the last pod Completed).
Grafana: "Konventix platform" and "Konventix sale" (app dashboards), CNPG +
pooler, Valkey, ingress-nginx. VictoriaMetrics queries (namespace `konventix`):

| What | Query |
| --- | --- |
| Web pods (HPA) | `kube_horizontalpodautoscaler_status_current_replicas{namespace="konventix",horizontalpodautoscaler="konventix-web"}` |
| CPU per role | `sum by (container) (rate(container_cpu_usage_seconds_total{namespace="konventix",container!=""}[1m]))` |
| Memory per role | `sum by (container) (container_memory_working_set_bytes{namespace="konventix",container!=""})` |
| Postgres connections | `sum by (pod) (cnpg_backends_total{namespace="konventix"})` |
| Pooler clients waiting | `max_over_time(sum(cnpg_pgbouncer_pools_cl_waiting{namespace="konventix"})[1m])` |
| Pooler max wait | `max(cnpg_pgbouncer_pools_maxwait{namespace="konventix"})` (+ `_maxwait_us`) |
| Pooler server use | `sum(cnpg_pgbouncer_pools_sv_active{namespace="konventix"})`, `sum(cnpg_pgbouncer_pools_sv_idle{namespace="konventix"})` |
| Valkey CPU per instance | `sum by (job) (rate(redis_cpu_user_seconds_total{namespace="konventix"}[1m]) + rate(redis_cpu_sys_seconds_total{namespace="konventix"}[1m]))` |
| Valkey ops per instance | `sum by (job) (rate(redis_commands_processed_total{namespace="konventix"}[1m]))` |
| k6 pods themselves | `sum by (pod) (rate(container_cpu_usage_seconds_total{namespace="konventix",container="k6"}[1m]))` — a shard pinned at its CPU makes the latency numbers its own |

The Valkey jobs are `konventix-valkey-metrics` (sessions, queue),
`konventix-valkey-cache-metrics`, `konventix-valkey-waiting-room-metrics`,
`konventix-valkey-stats-metrics`.

VictoriaLogs (LogsQL), counts and top offenders for the window:

```
kubernetes.pod_namespace:konventix _msg:"db.slow_query" | stats count()
kubernetes.pod_namespace:konventix _msg:"db.slow_query" | stats by (sql) count() hits | sort by (hits desc) | limit 10
kubernetes.pod_namespace:konventix _msg:"db.lazy_load" | stats by (model, relation) count() hits | sort by (hits desc) | limit 10
kubernetes.pod_namespace:konventix level:error | stats by (_msg) count() hits | sort by (hits desc) | limit 10
```

Plus the oversell report (step 5) and the Mailpit message count.

## Pass, fail, stop

Pass per tier: `passed: true` in every shard (no 5xx, error rate < 1 %,
landing and event page p95 < 300 ms, checkout start p95 < 2 s) **and**
`oversold: false`. A failing tier names its first bottleneck from the
captures above; tuning is a follow-up.

Stop the tier at once (delete the Job) when: 5xx climb past a handful a
minute; the pooler's `cl_waiting` stays above zero for more than a minute;
the Postgres primary or a Valkey instance is restarted or OOM-killed; another
namespace on the cluster suffers (nodes NotReady, ingress errors for other
hosts). Do not start the next tier after a failed one.

## Capacity notes

- **Web is the expected bottleneck at 10,000 VUs.** The dev web HPA tops out
  at 6 pods × 4 workers = 24 concurrent requests. Sign-in alone is a bcrypt
  verification per journey (cost 12, roughly 0.2–0.3 s of CPU), so 10,000
  logins are on the order of 2,500 CPU-seconds over the ramp.
- **The k6 pods need cluster room too**: one pod per 2,500 VUs at 1 CPU /
  2 GiB requested — 4 CPU / 8 GiB at 10,000, on the same nodes as the app.
  They spread one per node where possible.
- The waiting room admits 250 per 5 s (`--admit-per-interval`), i.e. 3,000
  a minute: 10,000 arrivals need about 3½ minutes to get through the door,
  which `HOLD=20m` covers. Admission runs from the scheduler's
  `commerce:waiting-room-tick` via Horizon.
- Quota and stock default to 2,000 each, so 1,000 and 2,500 shouldn't sell
  out while 5,000 and 10,000 do — the sold-out paths and the oversell check
  only mean something there.
- Reset leaves the deleted orders' invoice numbers as gaps in the load-test
  brand's range, their PDFs in the dev invoice bucket, the checkout consent
  rows, and stale counts in the event summary read models. That's all
  load-test-brand data and harmless on dev.

## Afterwards

Revert the `waitingRoom.ipCap` block in fleet, delete the secret
(`$K delete secret konventix-loadtest`), and leave the brand and users for
the next run (or lock them). Results go to `tests/Load/results/` and the
GitLab issue comment (German), with the table per tier and the first
bottleneck.

## Local rush (compose)

With no `BASE_URL` the script falls back to the seeded rush brand
(`konventix:seed --rush`, `DemoRushSeeder`), the `null` provider and
`results/summary.json` for `RushResultTest`:
`docker compose run --rm k6 run /scripts/ticket-rush.js`.
