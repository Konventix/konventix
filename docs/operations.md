# Operations

What an operator looks at and does when Konventix misbehaves. Alerts come
from `contrib/observability/alerts/konventix.rules.yaml` (ADR-0059); each
section below is the runbook anchor the rule's annotation names.

## Dashboards

Grafana folder "Konventix": `konventix-sale` (orders, payments, webhooks,
waiting room, messages, seating), `konventix-platform` (HTTP, queues, health,
runtime, database), `konventix-logs` (errors, request records, one
correlation id). Dashboards are generated from
`contrib/observability/src/`; an edit in Grafana is reverted on the next
resync.

## Finding a purchase

Every response carries `X-Request-ID`; error pages show it as "Reference";
a user can quote it. Paste it into the Logs dashboard's "Correlation id"
box. The panel shows the ingress access line (the id is its last field),
the `http.request` record with route, status and duration, every record
the request wrote, and the `queue.job` records of the jobs it dispatched,
in time order.

## Retrying a Stripe refund

A Stripe refund carries an idempotency key derived from its parameters
(0.24.0, `SdkStripeApi::refundIdempotencyKey()`): the payment, the amount and
the refund's sequence number, which is the count of reversals already
recorded against the payment. The key is therefore the same for every retry
of one refund until a reversal is recorded. That is the point: pressing
refund again after a timeout that recorded nothing gets Stripe's first refund
back instead of sending the money twice.

Stripe keeps a key's result for 24 hours and replays it, errors included.
After a definitive refusal (Stripe declined the refund, rather than the
request never arriving), pressing refund again with the same amount returns
the same error without asking Stripe afresh, even once the cause is fixed.
Either wait 24 hours, or refund a different amount (for instance in two
parts), which makes a new key. A timeout or a network failure is not
replayed this way: Stripe stores no result for a request it never finished,
so the retry is a real one.

## Paid, but the seat is gone

A buyer's money moved and the thing they paid for is not theirs any more. The
application tells operators about the first case below through a notice chain
(`commerce.payment-unapplied`), and that chain runs on **Horizon** (the
listener), the **scheduler** (`messaging:advance-notices` fires the stages) and
**mail**. When any of the three is down, nothing may arrive, so this section
starts from the database and the console, which need none of them. The notice
is a convenience, never the record.

### The three cases

| Case | What happened | Where it shows |
|---|---|---|
| **A. Unapplied money** | A payment succeeded for an order the sweeps had already called off (`cancelled`, or `abandoned`, D-CHK-01). The money is recorded `succeeded`, the order stays called off, the registration is gone (ADR-0057 point 9, `PaymentUnapplied`) | console: **Orders > Reversals & unapplied money** (`/admin/orders?view=reversals`) |
| **B. Paid order, dead registration** | The order is `paid` but the registration it settles is `cancelled` (for instance cancelled by hand while the money was on its way) | database only, query B |
| **C. Row ticket without a row** | A row ticket is paid (or its transfer is owed) and holds no row: the checkout hold ran out and every fitting row was taken (ADR-0090, design 6.4) | `KonventixRowTicketWithoutRow`; console: event seat assignment `admin/events/{event}/seating/unplaced`, listed first |

A single ticket whose seat claim is `unplaced` is not this case: it only waits
for the registrant to pick a seat.

### Finding them without Horizon, the scheduler or mail

Open the console and filter the orders list to **Reversals & unapplied money**
(case A), and the event's seat assignment page (case C). Both are plain page
loads. If the console is down too, run read-only SQL against the database (a
replica, or `kubectl cnpg psql` as in "Slow queries"). The first query is
`Payment::scopeUnapplied()` written out, so it is the definition, not an
approximation:

```sql
-- A. Unapplied money: succeeded payment, order called off
select o.brand_id, right(o.id, 8) ref, o.id order_id, o.status order_status,
       p.provider, p.amount, p.currency, p.created_at paid_at
from payments p join orders o on o.id = p.order_id
where p.status = 'succeeded' and o.status in ('cancelled', 'abandoned')
order by p.created_at;

-- B. Paid order whose registration is cancelled
select o.brand_id, o.id order_id, o.paid_at, o.total_gross, r.id registration_id, r.status, r.payment_status
from orders o join registrations r on o.settles_type = 'registration' and r.id = o.settles_id
where o.status = 'paid' and r.status = 'cancelled'
order by o.paid_at;

-- C. Row tickets that are confirmed but hold no row
select brand_id, event_id, registration_id, confirmed_at
from resource_claims
where row_seats_min is not null and state = 'unplaced' and confirmed_at is not null
order by confirmed_at;
```

Case B has no notice and no alert; it is found only by this query (or by the
buyer writing in). A buyer who says "I paid and my ticket is gone" is looked up
the same way: the orders list searches by payer name or e-mail, and the order
page shows the order's payments and reversals. The provider's own
dashboard (Stripe, Mollie, Unzer) is the third witness: a payment it shows as
paid that the console shows `pending` is a lost notification (below).

If you suspect the **payment itself** was never recorded (the buyer was charged
and the order still says unpaid), run the reconciliation by hand. It asks each
provider what happened to payments of the last seven days that the application
still holds as `pending`, and books the answer through the normal path:

```
kubectl -n konventix exec deploy/konventix-scheduler -- php artisan commerce:reconcile-payments --pending
```

A payment it finds settled lands in case A when the order was already called
off, and settles the order normally otherwise. It is safe to run any time and
at any frequency the provider tolerates (`--brand=<id>` narrows it).

### What to do

**Case A.** Decide per payment, in this order of preference:

1. **The registration can be saved.** There is no "reinstate" button
   (ADR-0057 point 9 did not build one). If the event still has quota, ask the
   buyer to register again, then refund the old payment (next point) or book
   it against the new order as a manual payment, so the buyer pays once.
2. **Refund it.** Open the order (`/admin/orders/{order}`), press **Refund
   unapplied payment**. The money goes back through the account it came from,
   without a credit note, and the payment leaves `succeeded`, which takes it
   off the list and refuses a second press. For `manual` payments the
   organizer wires the money back outside the platform; the button still
   records it (reference `manual:<order>`). Stripe replays a refused refund
   for 24 hours, see "Retrying a Stripe refund".
3. **Tell the buyer.** The application sends the buyer **nothing** for
   unapplied money (a mail saying "we have your money and did nothing" before
   an operator decided would be worse than silence). Write to them yourself.

**Case B.** Decide whether the cancellation or the payment is right. If the
cancellation was a mistake, the registration has to be re-created by the
organizer; if the payment stands, refund the order from its page (a full
refund of a `paid` order issues the credit note and `OrderRefunded`, which is
the right path here, unlike case A).

**Case C.** Open the event's seat assignment page, where the case is listed
first. Free a fitting row and move the row ticket into it, or cancel and refund
the registration. Many at once point at the checkout outliving the row hold:
see `KonventixRowTicketWithoutRow` for `RESOURCES_ROW_HOLD_MINUTES`.

### When the notice never came

The notice for case A is raised when the payment is booked, by a listener on
`PaymentUnapplied` that records it for Messaging's chain; the chain's stages
are fired by `messaging:advance-notices` (scheduler) and the mails and pushes
go out on the `messaging` queue (Horizon). It carries the dedupe key
`payment-unapplied:{paymentId}`, so raising it again never doubles it. Once
Horizon and the scheduler are back, a recorded notice advances on the next
tick and its mail leaves with the backlog; nothing needs replaying for a notice
that merely arrived late. A stage mail that exhausted its attempts is in
Horizon's failed jobs (see "Replaying failed jobs after an outage"). A notice
that was never recorded (the request died, Redis lost the event) is exactly
what the queries above find: the payments table is the truth, the notice only
the pager.

During an outage of the three, check the three queries at the start and the
end of the watch and after every deploy; they cost nothing.

## Replaying failed jobs after an outage

When Horizon, Redis or a dependency (mail transport, a provider API) was down,
jobs end up in one of three states. Tell them apart first, because only one of
them needs you.

| State | What it means | Action |
|---|---|---|
| **Waiting** | Queued in Redis while the workers were down | none; Horizon works them off when it is back. Watch `KonventixQueueBacklog` drain |
| **Failed** | Used up its attempts; a row in `failed_jobs` and in Horizon's failed list | this section |
| **Never queued** | Redis lost its queue (flush, failover without persistence), or the dispatch itself threw | not in any list; use the replay commands at the end |

### Seeing them

- Horizon, `admin/horizon/failed`: class, queue, time, exception, with a retry
  button per job. Horizon keeps failed jobs for a week
  (`config/horizon.php` `trim.failed` 10080 minutes), the `failed_jobs` table
  for 336 hours (the scheduler runs `queue:prune-failed --hours=336` daily).
- `kubectl -n konventix exec deploy/konventix-horizon -c horizon -- php artisan queue:failed` lists the table (`--json` for a script); the failed jobs are stored with `database-uuids`, so ids are UUIDs.
- The Logs dashboard "Failed jobs by class" panel and `queue.job` records with
  `outcome=failed` give the class and the exception without the payload.
- Count by class and time in SQL:

```sql
select queue, left(payload::json->>'displayName', 90) job, count(*) n,
       min(failed_at), max(failed_at)
from failed_jobs
group by 1, 2 order by n desc;
```

Group by the exception's first line when one class has two causes
(`left(exception, 120)`).

### Why so many fail at once: attempts

The default Horizon supervisor runs `tries => 1` (`config/horizon.php`
`defaults`), so a queued class without its own `$tries` fails on its first
exception. Most queued listeners and jobs set their own (3 or 5 attempts, with
backoffs of 10 and 60 seconds; `SendQueuedMessage` 3 attempts at 10 s, 60 s
and 5 minutes). Those that do not: `RefundUnitsOnRegistrationQuantityReduced`
(on purpose, see below), `PurgeBrandMedia`, and the two time-bounded ones
(`SendAnnouncementNotifications`, `RekeyGalleryMedia`, `retryUntil`). An outage
longer than the backoff therefore exhausts the retries of nearly everything it
touched, which is why a stack builds up.

### Retrying: by class, by queue, by time

Retry only after the cause is fixed, and in small steps, so you can watch the
first few succeed before the rest.

```
NS=konventix; H="kubectl -n $NS exec deploy/konventix-horizon -c horizon --"
$H php artisan queue:retry <uuid> [<uuid> ...]   # chosen jobs
$H php artisan queue:retry --queue=messaging      # every failed job of one queue
$H php artisan queue:retry all                    # everything: avoid, see below
```

`queue:retry` takes ids, a queue or `all`; it has no class or time filter. To
retry **by class or by time window**, select the ids in SQL and pass them in:

```
$H php artisan queue:retry $(kubectl -n konventix exec deploy/konventix-web -- php artisan tinker --execute 'echo DB::table("failed_jobs")->where("failed_at", ">=", "2026-11-20 10:00")->where("failed_at", "<", "2026-11-20 12:30")->where("payload", "like", "%ClassNameFragment%")->pluck("uuid")->implode(" ");')
```

or open the filtered rows in Horizon and retry them there. A retried job gets
its attempts back and its original payload, run by the current code.
A job that fails again lands in the list again, so a second pass never loops.

To drop jobs that must not run (see below) use `php artisan queue:forget <uuid>`,
or `queue:flush --queue=<name>` for a whole queue. Dropping a job is final: write
down what it was first.

### What is safe to replay, and what is not

Replaying a job is safe when running it twice does what running it once does.
That holds for these, by their own guards:

- **Projection and bookkeeping listeners** (Admission's presence projections,
  Resources' seat and station projections, Registration's
  `RecordOrderPaidForRegistration`, which skips a registration already `paid`,
  gallery re-keying, which skips what already moved): they recompute from the
  source or guard themselves. Retry freely, still one of each class first.
- **Operator notices**: deduped by key per subject (`payment-unapplied:{paymentId}`,
  `payment-failed:{orderId}`, ...). A replay is at worst a late notice.
- **Mail with a correlation key**: the registration mails
  (`registration.submitted`, `registration.confirmed`), the order confirmation,
  the payment-failed mail, the pickup-code mails, announcement waves and
  reply notices ask `MessageAlreadyLogged` before sending and send nothing a
  second time. A retry of the *listener* is safe even when the first run died
  after the mail was logged.
- **Announcement waves**: resume where they stopped; "a manual retry there is
  safe" (see "An announcement wave").

Do **not** replay blindly:

- **Anything that mails, when the mail was already sent.** `SendQueuedMessage`
  itself has no guard of its own: it sends what it is handed. A job that failed
  *after* the transport accepted the mail (the quota or log write threw) sends
  again on retry. Before retrying a `messaging` queue backlog, check the message
  log (`status = failed` rows are safe: nothing went out; `sent` rows must not
  be re-sent), and read the next point.
- **Mail that went stale.** A "complete your payment" or "your ticket is
  waiting" mail from three days ago, for an order that was paid or cancelled
  since, is wrong the moment it lands. For an outage longer than a few hours,
  look at the failed `messaging` jobs by age and `queue:forget` the ones whose
  moment has passed instead of retrying them.
- **`RefundUnitsOnRegistrationQuantityReduced`**: moves money and is built to
  run once; a refusal becomes an operator notice, not a retry. If one is in the
  failed list, look at the order's reversals first, then refund by hand.
- **Provider calls** (GameOps lease, configure and release jobs, Stripe, Mollie
  and Unzer refunds): check the provider's side first. These jobs are unique
  or lock-guarded, so a second copy is skipped rather than doubled, but the
  provider's state still decides whether the retry is wanted at all.
- **Anything older than what it acts on.** Waiting-room batches (`waiting-room`
  queue) of an ended sale admit nobody; the sale's `commerce:waiting-room-tick`
  is the source, not the failed job.

A first retry step that costs nothing: retry **one** job of each class, look at
the Logs dashboard for the `queue.job` outcome, then retry the rest of that
class.

### Never queued: the replay commands

When the queue itself was lost, the read models are rebuilt from their sources,
not from failed jobs. These are idempotent and send nothing (the same repairs
as in "Staffing" and "Backfilling ..."): `event:replay-details`,
`identity:replay-profiles`, `admission:replay-presence`, `resources:replay-seats`,
`resources:replay-stations`, `registration:announce-standing`,
`registration:announce-ownership`, `admission:announce-ownership`,
`competition:announce-entrants`, `agenda:announce-items`. Mail and payments are
not rebuilt this way: for payments run
`commerce:reconcile-payments --pending` (see "Paid, but the seat is gone"), for
mail find the registrations and orders without a message-log row under the
template and correlation key above and resend from the console.

## Slow queries

Three log records, all off by default and switched on per deployment
(chart values, `config/database.php`); each carries the request's
`correlation_id`, so the Logs dashboard's correlation box shows the whole
request around it.

- `db.slow_query` — one statement slower than `DB_SLOW_QUERY_MS`
  (production 250; 0 = off): `time_ms`, `connection`, `sql` and
  `location`, the first frame under `app/` or `app-modules/`. The SQL is
  the prepared statement with `?` placeholders — bindings are never logged.
  Each worker logs one statement at most once per 10 s; the next line's
  `suppressed` says how many it held back, so a slow database shows as a
  count rather than a flood.
- `db.slow_request_queries` — once per request or job whose queries add up
  to more than `DB_SLOW_REQUEST_QUERIES_MS` (default 1000), while
  `db.slow_query` is on: `total_ms`, `connection`. Octane resets the
  running total per request (`App\Observability\ResetQueryDuration`), the
  queue worker per job.
- `db.lazy_load` — with `DB_LOG_LAZY_LOADING=true`, production logs a lazy
  load instead of silently running it: `model`, `relation`, `location`;
  once per model and relation per request and at most once a minute across
  pods (a marker in the cache store — an evicted marker only means one more
  line). A model that was just created or no longer exists is not logged,
  as Laravel does not count it. Outside production strict mode still throws, so an N+1 found here
  is one the test suite never walked.

In VictoriaLogs (Explore, datasource VictoriaLogs):

```
kubernetes.pod_namespace:="konventix" _msg:="db.slow_query"
  | stats by (context.sql) count() calls, max(context.time_ms) worst, avg(context.time_ms) avg
  | sort by (calls desc) | limit 20

kubernetes.pod_namespace:="konventix" _msg:="db.slow_request_queries"
  | fields _time, extra.route, extra.job, context.total_ms, context.correlation_id

kubernetes.pod_namespace:="konventix" _msg:="db.lazy_load"
  | stats by (context.model, context.relation, context.location) count() lines
```

`pg_stat_statements` sees every statement, not just the slow ones and
not just the app's. The extension is not trusted, so the application
role cannot create it: the migration `2026_10_12_000000` skips it with a
warning, and operations create it through the `extensions` of the CNPG
`Database` resource. Then, as a role with `pg_read_all_stats` (the
`postgres` superuser via `kubectl cnpg psql`):

```sql
select round(total_exec_time::numeric, 0) as total_ms,
       calls,
       round(mean_exec_time::numeric, 1) as mean_ms,
       rows,
       left(query, 200) as query
from pg_stat_statements
where dbid = (select oid from pg_database where datname = current_database())
order by total_exec_time desc
limit 20;
```

`select pg_stat_statements_reset();` starts a fresh measurement, before a
load test for instance. Pulse (`admin/pulse` on the admin host) shows the
slowest queries, requests and jobs over its own thresholds
(`PULSE_SLOW_QUERIES_THRESHOLD`, `PULSE_SLOW_REQUESTS_THRESHOLD`,
`PULSE_SLOW_JOBS_THRESHOLD`; the chart sets 300/500/1000 ms) and cache
interactions sampled at `PULSE_CACHE_SAMPLE_RATE` (the old
`PULSE_CACHE_INTERACTIONS_SAMPLE_RATE` still works).

## Console search: typos and long text (0.41.0)

The console search (#677, ADR-0099) finds names with typos and reads long
texts. Both live in Postgres, with no extra service.

**What the migrations need.** Two contrib extensions, `pg_trgm` and `unaccent`
(`app-modules/platform/database/migrations/2026_11_05_200000_*`). Both are
trusted, so the app role can create them wherever it owns the database (staging
does). Where it cannot (a managed Postgres), an administrator runs this once
before the deploy, and the migration then passes on `IF NOT EXISTS`:

```sql
CREATE EXTENSION IF NOT EXISTS pg_trgm;
CREATE EXTENSION IF NOT EXISTS unaccent;
```

The same migration creates `public.konventix_unaccent(text)`, an IMMUTABLE
wrapper around `unaccent` that the indexes need. If `unaccent.rules` is ever
changed, every index that uses the wrapper has to be rebuilt (`REINDEX`).
The ten module migrations `2026_11_05_2001…2010` add the GIN indexes: trigram on
account name, e-mail and username, registrants, attendees (`admission_people`),
order billing name, organisation and e-mail, and content title and slug; full text on
content entries, FAQ entries, support messages, programme items, competitions
and events. They are additive and reversible (`migrate:rollback` drops them,
the extensions stay).

**How long, and who waits.** `CREATE INDEX` takes a SHARE lock: reads continue,
writes to *that table* wait until the index is built. Measured here on 100,000
rows: each trigram index 0.1 to 0.4 s (3 to 6 MB), the content full-text index
1.2 s on 20,000 entries with 1.5 KB bodies. There is no production data to
measure; assuming 500,000 users or orders (five times the test) expect a few
seconds per trigram index and up to 10 s for the content index, so the whole
set builds in well under a minute and writes to `users` or `orders` stall for
at most a few seconds at a time. Run the migration in the normal deploy window;
nothing needs a maintenance page.

**How to tell fuzzy search works.** In the console, search a name with a typo
("lindkvist" for a "Lindqvist" account, five or more characters): the account
is found. A four-character term never goes fuzzy, and a term that already
matches plainly never adds look-alikes. In the database, as a role that can read
the index statistics:

```sql
select indexrelname, idx_scan from pg_stat_user_indexes
where indexrelname like '%\_trgm\_idx' or indexrelname like '%\_fts\_idx'
order by idx_scan desc;
```

`idx_scan` rises with searches once the tables are large enough for the
planner to prefer the index (on a few hundred rows it scans the table, which is
right). A slow source shows as `incomplete` in the palette's answer and as a
reported `canceling statement due to statement timeout`; each source is held to
`SEARCH_STATEMENT_TIMEOUT_MS` (default 2000) with `SET LOCAL`, which PgBouncer's
transaction mode allows. `SEARCH_TOTAL_BUDGET_MS` (default 4000) bounds the
search as a whole: the sources run one after another in one transaction that
holds a PgBouncer server connection, so once the budget is spent the remaining
sources are skipped and the answer is `incomplete`; fuzzy passes are skipped
first (from half the budget on), and the statement timeout of the last query
shrinks to what is left. `0` switches the total off. `SEARCH_WORD_SIMILARITY` (default 0.5) is how much of a
typed word must be found in a stored name; raise it for stricter matching.

**What the logs hold of a search.** The palette's live answer is a `POST
/admin/search/results` with the term in the body, so the ingress access log
never sees what is typed while typing. The full results page is
`GET /admin/search?q=…` (shareable like a list page, D-SRC-02), and that
`?q=` is in the access log exactly as the `search=` of a list page is, so the
proxy's access log is as sensitive as the console's lists. The application's
`http.request` line logs the method, route name, status and duration, no query
string. A failed source is reported as `Search source "…" failed:` with the
exception class, the SQLSTATE and the SQL with `?` placeholders (D-SRC-07: never
the term, so a timeout does not write a name or address into the error log or
Sentry); `db.slow_query` logs placeholders too. A reporter such as Sentry records the
request URL of an error event, so a page's `?q=` can reach it there.

## Triggering each alert once

Acceptance for #168: every alert fired on purpose and received. Record
date, alert names and recipient under the alert's section when done.

**Recipient and on-call.** Every alert carries `team=konventix`, and every
`team=konventix` alert takes Alertmanager's default route (there is no
per-team routing tree) in `fleet-workloads/infrastructure/victoria-metrics/fleet.yaml`
to the `email` receiver, which names one address:
`ops@example.org`, with `send_resolved: true` so the same
address hears when an alert clears. That person is also the on-call for the
sale day; there is no separate escalation contact. (The on-call roster of
[Notification chains and on-call](#notification-chains-and-on-call-0370) pages
people about notices raised by the application, such as a support request or a
payment problem; it is independent of Alertmanager and does not route these
alerts.) A second recipient is a
comma added to that receiver's address list, in git, in the fleet-workloads
repo — not a change this repo can make.

- `kubectl -n konventix scale deploy konventix-horizon --replicas=0`, wait
  ten minutes: KonventixHealthCheckCritical (Horizon), KonventixRoleUnavailable,
  and once jobs queue up, KonventixQueueBacklog. Scale back to 1.
- `kubectl -n konventix scale deploy konventix-scheduler --replicas=0`,
  wait ten minutes: KonventixScheduleStale, then KonventixHealthCheckCritical
  (Schedule). Scale back.
- `kubectl -n konventix exec deploy/konventix-web -- php artisan tinker
  --execute 'Log::error("alert probe")'`: KonventixErrorsLogged within five
  minutes.
- KonventixDatabaseBackupMissing fires on its own on an instance that never
  completed a backup.

The other twenty — KonventixMetricsDown, KonventixHealthCheckFailed,
KonventixQueueJobsFailing, KonventixWaitingRoomStuck, KonventixWebhookSilence,
KonventixStripeWebhookRejected, KonventixPaymentFailureRate, KonventixHttp5xxRate, KonventixCheckoutSlow,
KonventixWalArchivingFailing, KonventixPodsRestarting,
KonventixResourceHoldSweepStale, KonventixRowTicketWithoutRow, KonventixLabelStationStalled,
KonventixClaimInviteMailFailing, KonventixMailQuotaExhausted, KonventixHardBounceSpike, KonventixBounceCollectorStale,
KonventixLowQueueBacklog and KonventixMigrateJobFailed — are not triggered
by hand for #168; each has a `vmalert-tool` unit test in
`contrib/observability/alerts/tests/konventix.rules.test.yaml` that shapes an
input series so the rule's expression fires and asserts the labels vmalert
reports, which is the acceptance in place of a live trigger. Two of those
nineteen need more than the unit test to prove the *metric*, not just the
rule, is honest: KonventixWebhookSilence and KonventixPaymentFailureRate are
proven by running a sandbox payment flow — a Stripe test-mode webhook
withheld, and a run of declined test cards. KonventixWalArchivingFailing,
KonventixPodsRestarting and KonventixMigrateJobFailed are platform-side,
sourced from CNPG's and kube-state-metrics' own exporters rather than
anything this application emits, so they are observed when they occur in the
cluster rather than provoked.

## A console page answers 403 to the operator admin

Capabilities are per scope (ADR-0029, amended by #163). An **operator
user** — anyone holding a role of the *operator* scope, such as "Operator
Admin" — works with that scope's grants and sees every brand of the
operator. A **brand user** — someone holding brand roles only — works with
the roles they hold on the brand selected in the console's brand picker,
and sees only the brands they hold a role on. Since 0.6.3
`permissions:sync` (the migrate hook runs it on every deploy) re-grants
Operator Admin and every uncustomised brand default role every capability
the release declares for them (`roles.customized_at` marks a role the
operator narrowed). On a 403, run `php artisan permissions:sync` once and
reload; a role narrowed on purpose is reported as `skipped` and has to be
widened by hand. Then check the role's grants under Roles, and for a brand
user check that the brand picker shows the brand the page belongs to — the
user's role on another brand does not count here. `permissions:sync` strips
operator-only grants from brand roles (customised or not) and lists them, one
`Revoked operator-only grants from [role] on [brand]: …` line per role.

### Rolling back past the removal of fifteen unused capabilities (0.32.1, #516)

The migration `2026_10_26_100000_remove_unused_capabilities` deletes fifteen
capability rows and every grant of them, and its `down()` restores nothing. A
rollback to 0.32.0 followed by `permissions:sync` declares the fifteen again
as rows **without grants**. That is harmless: no code in 0.32.0 checked them
either (the release removed them for exactly that reason), so there is
nothing to re-grant. Do not hand-restore grants to roles.

## Console sign-in through OIDC

Staff log in to the console with the operator's identity provider (#534,
ADR-0083). Off until an issuer, a client id and a secret are set and the
switch is on (Helm or the console's "Konsolen-Login" page).

### Registering the console at the identity provider

- A confidential client using the authorization-code flow; PKCE (S256) is
  always sent.
- One redirect URI: `https://<admin host>/auth/oidc/callback`. Brand hosts
  never take part.
- The issuer and the endpoints it announces must be https (http only with
  `APP_ENV=local`).
- Scopes `openid profile email groups` (the default; `CONSOLE_OIDC_SCOPES`
  or the page change it). The ID token, or else userinfo, must carry the
  groups claim (default name `groups`) and `email`; `email_verified` must be
  `true`, and the existing account must have confirmed its own address, for
  an existing account to be linked by its address.
  - Authentik: the default `profile` scope mapping already emits `groups`
    (group names).
  - Keycloak: add a "Group Membership" mapper with claim name `groups`
    ("Full group path" off, unless the mapping uses paths such as `/staff`).
  - Entra ID: "Token configuration -> Add groups claim"; it emits group object
    ids, so the console mapping lists the ids.
- Map at least one group to a console role on the page before anyone tries:
  without a mapping nobody is created or let in.

### Helm values

`consoleOidc.enabled`, `.issuer`, `.clientId`, `.scopes`, `.buttonLabel`,
`.groupsClaim`, `.enforce` render `CONSOLE_OIDC_*` into the ConfigMap when
set; `consoleOidc.breakGlassEmails` (a list) renders
`CONSOLE_OIDC_BREAK_GLASS_EMAILS`, falling back to `install.adminEmail`.
The client secret is `CONSOLE_OIDC_CLIENT_SECRET` in the `social` secret
group (OpenBao path of `secrets.social.baoPath`); writing it to OpenBao is
an operator step. The client secret is the only encrypted field of the
console page's row. A value saved on the page wins over the configuration,
except the break-glass list, which exists only in the configuration. With
"SSO only" on and `install.adminEmail` empty the list is empty: set
`consoleOidc.breakGlassEmails` (the chart warns in `values.yaml` and
`NOTES.txt`), or the CLI below is the only way back.

### When the identity provider is broken

With "SSO only" in force (sign-in on, SSO only on, issuer, client id and
secret set) the console host refuses password, passkey, reset and social
login to every address off the break-glass list, also while the provider
cannot be reached. The break-glass addresses can still log in with a
password or passkey (login page -> "Notfallzugang"). Without one at hand:

```
kubectl -n <namespace> exec deploy/<fullname>-web -- php artisan identity:console-sso:disable
```

`<fullname>` is the chart's release fullname (the deployment is
`<fullname>-web`). The command clears the console page's "enabled" and "SSO
only" values (audited as `identity.console-sso.switches-reset`, written only when it
actually cleared something); the configuration then decides. If the command warns that the configuration
itself enforces, set `consoleOidc.enforce: false` in the values and redeploy.

Known limitation: a break-glass reset mail ("Passwort vergessen") is not sent
for an account without a brand membership on an instance with more than one
brand. The CLI above is the way out there.

### Reading a refused sign-in

The Platform dashboard's row "Console sign-in" counts
`konventix_identity_console_oidc_sign_ins_total` by `outcome`. Each refusal
also logs `identity.console_oidc.refused` with `outcome` and a `reason` code
(for example `token_exchange`, `signature`, `expired`, `audience`, `nonce`,
`issuer`, `userinfo`; empty when there is none) and never a name or an
address. `no_role` / `no_console_access` mean the group mapping grants
nothing that opens the console; `address_conflict` means the provider sent no
verified address, or the address belongs to a local account that has not
confirmed it, or the account is linked to a different subject.

## Closing sign-up

Operator settings in the console, "Let visitors create accounts": off, the
sign-up form and the Steam sign-up step send a stranger to the login page
with a note that sign-up is closed, and the login page drops its "Sign up"
link. Existing accounts log in as before. `SIGNUPS_ENABLED=false` in the environment (the chart's
`app.signups.enabled`) closes sign-up for the whole instance whatever the
switch says — the console then shows why beside the switch — which is what a
test system on a public host wants.

## Bot protection on sign-up and sign-in (0.44.0)

Since 2026-11-09 bots created accounts every hour or two (mostly from Tor exit
nodes, 33 of 34 never confirmed) and a distributed run guessed passwords at
the login, at most ten attempts from each of about four hundred IPs. Three
protections answer that (#767, #768, #769; D-BOT-01 to D-BOT-03). Each is
**on by default** and has its own environment variable, so one can be
switched off without the others. None needs a chart value; set the variable
on the app, scheduler and worker roles alike.

| Variable | Default | Turning it off |
| --- | --- | --- |
| `BOT_GUARD_SIGNUP_FORM` | `true` | The sign-up form and the social completion step stop carrying the hidden field and the signed time stamp, and the server stops asking for them. |
| `BOT_GUARD_SIGNUP_MIN_FILL_SECONDS` | `3` | Not a switch: the shortest time between the form being delivered and being sent. `0` keeps the honeypot and the signed stamp but allows an instant submit. |
| `BOT_GUARD_TOR_BLOCK` | `true` | Registration from a Tor exit node is allowed again, and the hourly fetch of the exit list stops. Sign-in over Tor is never blocked. |
| `BOT_GUARD_TOR_LIST_URL` | the Tor Project's bulk exit list | The source of the list. |
| `BOT_GUARD_TOR_LIST_MAX_AGE_HOURS` | `24` | A list older than this blocks nothing. |
| `BOT_GUARD_LOGIN_ACCOUNT_LIMIT` | `true` | Failed sign-ins are no longer counted per address and wrong passwords are no longer refused beyond the ceiling; the five a minute per address and IP stay. |
| `BOT_GUARD_LOGIN_ACCOUNT_LIMIT_ATTEMPTS` / `_MINUTES` | `20` / `60` | Not switches: failed attempts per submitted address, across all IPs, per window. |

**What a refusal looks like.** A refused sign-up creates no account and sends
no mail; the form shows one neutral message ("We could not complete your
sign-up. Please reload the page and try again."), or for Tor a friendly one
that points to support. A person who is refused by mistake (a form sent in
under three seconds by a password manager, a tab left open for more than a day)
reloads the page and tries again. The reason is only ever in the counter
`identity_signups_refused_total{reason}` (`tor`, `honeypot`, `too_fast`,
`stamp_invalid`) and in a log record `identity.signup_refused` that carries the
reason and nothing else: no address, no name, no IP.

**The Tor list.** The scheduler runs `identity:refresh-tor-exit-list` hourly
(minute 7) and keeps the list in the persistent cache with its fetch time. A
failed fetch (the Tor Project down, no route out of the cluster, a truncated
answer under 20 addresses) keeps the last list and logs
`identity.tor_exit_list.fetch_failed`; registration never waits for it.
`identity_tor_exit_list_age_seconds` on the platform dashboard (row **Sign-up
and sign-in abuse**) is the number to watch: past 24 hours the list blocks
nothing, which is the safe failure. Fetch it by hand with
`php artisan identity:refresh-tor-exit-list`. The client address is the one
`TRUSTED_PROXIES` resolves; if the ingress does not preserve it, every sign-up
looks like it comes from the proxy and the Tor check never matches.

**The account limit.** Failed sign-ins are counted per submitted address,
from any number of IPs, over an hour. Beyond 20 a wrong password is refused at
once with "Too many failed sign-in attempts for this account" (and keeps
counting); **the right password always signs in and clears the counter**, so
nobody can lock an account out by guessing at it (operator decision
2026-11-11). The counter is keyed on a hash of the address and the window runs
out by itself. Guessing stays expensive through ALTCHA from the fourth failure
(D-BOT-04). `identity_login_account_limited_total` counts the wrong attempts
refused beyond the ceiling.

## Sign-in providers (Steam, Discord)

Whether people may sign up, log in and link an account with Steam and Discord
(#533, ADR-0082) resolves per brand: the brand's override, else the
operator's setting (console, **Identity › Sign-in providers**), else the
environment — `SOCIAL_STEAM_SIGNUP/LOGIN/LINK` (default on) and
`SOCIAL_DISCORD_SIGNUP/LOGIN/LINK` (default off), the chart's
`social.providers.<provider>.*`. The console host has no brand and uses the
operator's values. Every save is audited as
`identity.social-provider-settings.saved` (who, which provider, which switches
changed, whether a credential changed — never a value).

### Setting up Discord

1. In the Discord developer portal (`https://discord.com/developers/applications`),
   create one application for the operator and open **OAuth2**.
2. Copy the **Client ID**; **Reset Secret** and copy the **Client Secret**.
3. Under **Redirects**, add every URL the console's Sign-in providers page
   lists for Discord: `https://<host>/auth/discord/callback` for each brand
   host and for the console host. Discord accepts ten; past that, register
   the hosts people actually sign in on. A missing URL shows Discord's own
   "Invalid OAuth2 redirect_uri" page before anybody comes back.
4. Either enter the pair on the console page (only the client secret is stored encrypted; a saved value wins), or put
   `DISCORD_CLIENT_ID` and `DISCORD_CLIENT_SECRET` into the OpenBao entry of
   the chart's `social` secret group (`secrets.social.baoPath`, beside
   `STEAM_API_KEY`). The ExternalSecret refreshes within
   `externalSecrets.refreshInterval`; the pods read the environment at start,
   so restart the web role afterwards
   (`kubectl rollout restart deployment/<fullname>-web`). Writing OpenBao is
   an operator step.
5. Switch Discord on — on the console page, or with
   `social.providers.discord.*` in the values.

Discord asks for `identify email`. The address only pre-fills the sign-up
form; the ordinary verification mail follows.

### When something is off

- **Discord shows "Unavailable"** — the client id or secret does not resolve.
  Removing the pair takes Discord offline everywhere at once; the switches
  keep their values for when it returns.
- **"That sign-in could not be completed"** after Discord — the secret was
  rotated at Discord but not here, or the session lost its `state` (the
  person switched hosts mid-way). Enter the new secret.
- **Somebody cannot log in after a switch went off** — they can reset their
  password; every account a provider created has a real address. The console
  counts these accounts before log-in is switched off.

## Opening seating on an event

Order matters, because a registration only grows a seat claim at the moment
it is confirmed:

1. Create the seat categories under Categories in the operator console.
2. Give each category its own quota under Quotas, sized to the number of
   bookable places, and point the quota's Category field at it. Blocking a
   place or reserving one for the organisation then takes a unit off the
   sale the way a purchase does, and giving either back offers the unit to
   the waitlist.
3. Set the seating grant on every entry under Registration types that should
   come with a place, and pick the category it grants.
4. Import or draw the hall plan under Seating plans and publish it.

Unpublishing a plan to edit it does not stop the category selling. The quota
is untouched, registrations still sell and confirm, and their seat claims wait
`unplaced` until the plan is published again, at which point the picker serves
them.

**Cutover hand-over (Eventula import):** step 3 has to happen before the
Eventula import runs. The importer carries users, events and orders only --
it does not carry seating -- and a registration that was already confirmed
when its type had no seating grant gets no claim, so those participants never
see the picker. There is no backfill command: a claim is only created when a
registration is confirmed or amended, so an already-confirmed registration on
a type that gained the grant afterwards needs an amendment adding that grant.
The amendment id keys the claim, so replaying the same amendment adds
nothing.

### Row tickets: the seat reminders and the list of open ones (0.35.0, D-RES-13, #614)

`resources:remind-row-seats` runs every quarter hour at 6/21/36/51 (scheduler
role, `withoutOverlapping(15)`). On the morning seven days and again one day
before an event, at 09:00 **on the event's own clock** (its zone, so the hour
is right on both sides of a clock change), it sends `resources.row-seat-reminder`
to every holder of a row ticket's ticket who has not picked a seat in the row
and to the buyer while tickets have no holder (one mail for somebody who is
both). Row tickets only; a single ticket picks after confirmation and is never
reminded. No seat is assigned and check-in is not blocked. The mail is
transactional (no topic, no opt-out), so it also counts against the mail quota;
an outage that skipped the first morning sends only the second stage, and
nothing is sent once the event has started, for a cancelled or archived event,
or for a brand with Resources off. A registration awaiting a bank transfer has no
tickets yet and gets no reminder.

Each claim, person and stage is sent exactly once: the receipt
(`resource_row_reminders`) is written under the claim's lock before the mail is
queued and handed back when the send threw, so the next tick retries; a person
with no address keeps their receipt (`refused`, not retried). To send one
again by hand (an organiser asked), delete that person's receipt for the claim
and stage and let the next tick run. The organiser's list shows the time of the
last reminder per person. `resource_row_reminders_total{stage,outcome}` counts
`sent`, `refused` and `failed`; a run of `failed` on the morning before an event
is a mail pipeline that is down (the sale dashboard's Seating row).

The reminders need each event's zone on `resource_event_windows.timezone` and
whether it was cancelled (`cancelled_at`): the migration copies both once from
`events`, `EventCreated`/`EventRescheduled`/`EventCancelled` keep them current,
and `event:replay-details --with-state` rebuilds them (a window without a zone
is simply not reminded about).

The seat assignment page (`admin/events/{event}/seating/unplaced`) has two tabs
beside the claims. **Row tickets without a seat** lists the tickets nobody has
picked a seat for (row, group, holder or "not handed out", buyer, last
reminder; filter by row). **Open row tickets** lists the rows held without a
clock for an approval, an unpaid bank transfer or invoice, or a payment at the
entrance — with the transfer's due day, overdue marked on the brand's own
calendar, and links to the existing hand-cancellation lists (the orders
awaiting settlement, the event's door desk). **Nothing is cancelled
automatically** (ADR-0071 point 7, D-RES-10): the operator cancels the unpaid
order there, which frees every place and the quota units. The dashboard's
"needs attention" line `resources.unplaced.{event}` counts the tickets without
a seat and the overdue transfers with the claims, and warns within seven days of
the start. Gauges: `resource_row_holders_unpicked`, `resource_row_tickets_pending`
(by reason) and `resource_row_tickets_overdue`.

### Seats of a closed event are locked for self-service (0.35.1, D-RES-15, ADR-0092, #622)

Once an event is **concluded, archived or cancelled**, a buyer or holder can no
longer pick, change or give up a seat, switch rows or rename the group; the
seat picker shows the plan read-only with "This event is over…". The trigger is
the event's lifecycle state, not its end date: a past event that is still
`published` stays open until someone concludes it in the console. The
organiser's seat tools (place, reserve, release, move a row, swap) and the
system paths (the release on a cancellation or refund, expiring holds) keep
working on a closed event, which is how it is corrected.

The lock reads `resource_event_windows`: `concluded_at` (new in 0.35.1, from
`EventConcluded`), `archived_at` and `cancelled_at`. **After the deploy** the
migration has already copied the closing of every event that is concluded,
archived or cancelled by state (the stored instant, else `updated_at`); run the
replay once to restate it from the contract, safe to repeat:

```
vendor/bin/sail artisan event:replay-details --with-state
kubectl --context rancher -n konventix exec <web pod> -- php artisan event:replay-details --with-state
```

Check an event with `select concluded_at, archived_at, cancelled_at from
resource_event_windows where event_id = '…'`: any one of the three set means
closed. An imported upcoming event (e.g. SX31) stays open until it is
concluded; there is no clock rule, so to lock a past event that is still
`published`, start it and then conclude it in the console (an event concludes
only from running; cancelling or archiving also closes it).

## Handing a participant their ticket

A ticket is self-service: the buyer downloads every admission their
registration granted from `/my/registrations/{registration}/ticket`, and
anyone who has claimed an admission downloads their own from `/my/tickets`.
There is no admin route that generates a participant's ticket on an
operator's behalf — that document is deliberately participant-facing only
(ADR-0061). When someone at a desk cannot self-serve (no account, a device
that will not open the mail), the operator equivalent is the **badge**, not
the ticket: `GET /admin/admissions/{admission}/badge` (`BadgeController`,
behind `admission.print-badge`) prints the physical identity document
check-in already reads, from the same KVX1 token. Sending someone to the
door with a printed badge and no ticket is normal; the two documents carry
the same scannable code.

An admission with no linked holder account (`holder_user_id` is null) has no
row in anyone's `/my/tickets` — group and B2B bookings look like this until
a claim link is used. The buyer's own
`/my/registrations/{registration}/ticket` still lists every admission the
registration granted, holder or not, so a buyer can always retrieve every
ticket their registration paid for, claimed or otherwise.

### A ticket that stays locked

Since 0.34.0 a competition entry or a pickup order can lock the ticket it
rests on (ADR-0085): the buyer's ticket manager and the console ticket page
show *Ticket locked — Locked by …*, and nobody can take the ticket back,
name another holder or send a claim link while the lock stands. The module
that set the lock releases it when its record ends; a cancellation, refund,
quantity reduction or crew release releases it too, and is never refused.

If the record behind a lock is gone and the lock is still there — the
origin module never sent its release — list and release it by hand:

```
vendor/bin/sail artisan admission:release-locks ADMISSION_ULID --dry-run
vendor/bin/sail artisan admission:release-locks ADMISSION_ULID [--origin=competition] [--reference=ULID]
```

The admission ULID is the one in the console ticket URL
(`/admin/tickets/{admission}`). The dry run prints each lock's origin,
reason, reference and label. Check with that module first that the
reference really is gone (a withdrawn entry, a handed-over order): a lock
whose record still stands is released all the same, and its origin is told
`released`, so it will not lock the ticket again by itself. Admission cannot
check this for you; it may not read the other module's tables (ADR-0004).
`admission_ticket_locks_total{outcome="refused"}` on the sale dashboard
counts lock requests Admission turned down — a run of them is a holder
change racing an entry, or an origin sending keys that do not fit
(an origin or reason over 64 characters, a reference that is no ULID).

### The brand's entrance signing key

Every KVX1 code — on a ticket, on a badge, in the entrance API — is signed
with the brand's own Ed25519 keypair, and a door verifies it against the
published public keys without asking the server anything (ADR-0033). The
key is per brand, not per event: one `entrance_signing_keys` row that can
still sign is all a brand ever needs.

**While a brand has none, it cannot issue a single code.**
`IssueAdmissionToken` refuses to sign rather than mint something a door
would reject, so every ticket download, every badge print and every ticket
page for that brand answers 500 with `Brand [...] has no active entrance
signing key`. This is not a slow degradation an operator notices on the
dashboards; it is the buyer's first ticket download failing.

A brand created in the console gets its key the moment it is created
(Platform raises `BrandCreated`, Admission mints on it). A brand that came
from `konventix:install`, from a seeder, or from before this shipped gets
one on the deploy path: `konventix:migrate` — the migrate Job, behind the
same `AUTO_MIGRATE` gate as the migrations and `permissions:sync` — ends
with

```
vendor/bin/sail artisan admission:rotate-signing-key --all
```

which mints **only** for brands that have no key able to sign and reports
how many it touched. It is safe on every release and safe to run by hand at
any time.

**Rotating one brand** is the other mode, and a deliberate act:

```
vendor/bin/sail artisan admission:rotate-signing-key <slug-or-ulid>
```

It always mints a new key and retires the brand's previous ones. Rotate
when a private key may have leaked — a copied database dump, a shared
`.env`, a disposed server — and otherwise leave it alone; there is no
scheduled rotation and none is owed, because the keys never leave the
application's own database and are encrypted at rest. **Retiring is not
deleting.** A retired key stops signing immediately but keeps *verifying*
until its `expires_at`, which is a month past a token's own lifetime, so
every QR already in an attendee's wallet keeps working and no ticket needs
reissuing. Nothing about rotation is visible to a participant.

After rotating: nothing else to do. Doors refresh the published key set
from `/api/entrance/signing-keys` on their next sync, and a door that has
not synced yet still verifies the codes it is shown, because the key that
signed them is retired rather than gone.

### Rotating APP_KEY: pin the admission pepper first

Every ticket's nonce hash is an HMAC over a pepper. Unless
`ADMISSION_TOKEN_PEPPER` is set, that pepper is derived from `APP_KEY`, so
rotating `APP_KEY` (moving the old key into `APP_PREVIOUS_KEYS`) changes it
and every ticket already issued reads as superseded at the door. The pepper
must therefore be held separately from `APP_KEY`, and pinned to the value
currently in force before the rotation, so no hash changes:

```bash
kubectl -n <namespace> exec deploy/<web-deployment> -- php artisan tinker --execute 'echo config("admission.token_pepper");'
```

Store that output as `ADMISSION_TOKEN_PEPPER` in the app secret (OpenBao
`kv` mount, path `rke2/prod/workloads/<namespace>/app`), roll the pods, and
only then rotate `APP_KEY`. Pinning the current derived value is safe at any
time; it changes nothing. The `AdmissionTokenPepperCheck` health check
reports a warning while the pepper is still derived from `APP_KEY`, and goes
green once the variable is set.

### A superseded-nonce refusal at the door

`CheckInRejectionReason::NonceSuperseded` means the presented code is real
but is not the admission's *current* one — someone is scanning an older
printout or QR after the admission's token was rotated
(`IssueAdmissionToken::rotate()`, run only on a deliberate reissue, never on
an ordinary download). The fix is always the same: the holder needs their
current ticket, downloaded fresh from `/my/tickets` or reprinted as a badge
from the console. This is not paged — the observability task deliberately
adds no alert for it (ADR-0059 point 8), because a refusal is already
visible to the person standing at the door — but
`admission_tokens_superseded_total` on the Sale dashboard's "Tickets and
calendars" row is what an operator watches during a sale: a steady trickle
is reissues behaving as designed, a spike against one event is worth asking
about.

### Checking a guest in at the console desk

A guest whose QR code does not work (dead phone, no printout) is found by
name, email, username or ticket reference on the event's attendee list
(`/admin/events/{event}/attendees`, the Attendees button on the event
dashboard) and checked in from the row's menu or from the ticket page
(`/admin/tickets/{admission}`). The console writes through the same core as
the door, so it refuses exactly what the door refuses — a revoked ticket, a
day the ticket is not valid on, a re-entry the event does not permit — and
says why in the dialog; the operator answers the ticket's outstanding door
checks there, and a refusal is recorded while the guest still goes in, as at
the door (ADR-0066). The desk needs `admission.check-in-attendees`, held by the
**Einlass** default role every brand gets from `permissions:sync`; assign it
under Roles and the door staff sees the attendee list and ticket pages,
nothing else. Console check-ins and check-outs count in
`admission_console_check_ins_total` by `outcome` (`in`, `out`, `refused`); a
desk carrying the whole door shows up there as a climb against a flat door
scan rate, which is the sign the scanners are down. The writes are
rate-limited at 60 a minute per account.

Door check-ins undone from the tablet (within five minutes, by the device that
made them) count in `admission_check_ins_cancelled_total` by `brand`; refusals
are not counted. The Sale dashboard charts it as "Check-ins cancelled" and
"Cancelled check-ins per hour". It is not paged: an undo is an operator's
correction, and a cluster at one gate is read from the panel (a scanner reading
the wrong thing, or staff scanning twice).

**Pairing a door tablet:** Einlass page, Devices, Add device; scan the QR with
the tablet's camera app (the QR is shown once). It opens the door app, which
stores the token in IndexedDB and removes it from the address bar. Revoking a
device wipes the tablet at its next request; a device also stops working at its
`expires_at`, and legacy devices keep no expiry. Run `permissions:sync` after
deploy so the Einlass role gains `manage-checkpoints` and `view-check-in-log`.

### Door search and crew names on devices — the privacy paperwork

Not code, and nothing deploys it for you. From the entrance PWA release (#328) a door device can search
attendees by name, ticket reference or handle (`GET /api/entrance/search`,
online only) and stores the display names of the event's crew for the
operator name tag. Before the first event that uses it, **add both to the
record of processing activities and to the privacy notice**: attendee names
shown on a door device's screen (never stored there, every search audited with
device, name tag and result count; the audit entry never holds the query), and crew display names
held on paired devices until revocation, expiry or any 401 (ADR-0033, amended
2026-09-30). Searches are limited to 30 a minute per device; a door reporting
"too many searches" is a person typing the alphabet, not a fault. The audit
entries are `admission.entrance-search` in the audit log.

**Open operator decision: search terms in logs.** Search is
`GET /api/entrance/search?q=`, so the partial names typed at the door travel in
the URL. They land in the ingress access log and in the request URL of any
Sentry event from a 500 on that route (the app's own `http.request` log line
carries the route name only). Options: (a) accept it and name it in the record
of processing activities together with the ingress log retention; (b) an
ingress log filter for `/api/entrance/search` plus a Sentry `before_send`
scrub of `q`; (c) switch the endpoint to POST (a spec change). The record of
processing activities must reflect whichever option is chosen.

### Handing over pre-orders at a door tablet — the pickup point

From 0.34.1 (ADR-0087 point 6, #607) a door tablet can hand over pre-ordered
goods (the drinks pre-order) the way the console's "Abholungen" page does:
scan the guest's pickup QR (`KVXP1.…`) or type the code, see the lines and
what is left, choose how many go out, confirm the age for 16/18 goods, hand
over. **A device may do this only at a checkpoint that is a pickup point**,
and that is the one thing to configure: Einlass page, Checkpoints, add or
rename the checkpoint and tick **Pickup point** (needs
`admission.manage-checkpoints`, which the Einlass role holds). Every device
enrolled there gets the **Pickup** button at its next sync (the delta's
`checkpoint.hands_over_pickups`, within the poll interval); untick it and the
next request from those devices is refused with 403 (audited as
`authorization.denied` for `admission:entrance-device`). No new permission,
no device re-pairing. The flag is Admission's and independent of the pickup
station on the hall plan, which is what the shop names as the place to
collect (D-COM-25); put the tablet at that station.

From 0.35.0 (D-ADM-09, #620) a checkpoint can also name the **station of the
event's plan it stands at**: Checkpoints, add or rename, choose a **Station**
(the stations of the published plan that are switched on; check-in and pickup
first). The tab shows the station with a "Show on plan" link, and the tablets
show "Station: …" in their header with the next sync. It is guidance only:
choosing a pickup station does **not** tick *Pickup point* — the tab says so
and offers *Hand over pickups here* in one click, and says the opposite when a
checkpoint hands over pickups but stands at no pickup station. A station that is
withdrawn, switched off or removed keeps the binding ("No longer on the plan",
and the tablets show nothing) until you pick another. **After the deploy run
`vendor/bin/sail artisan resources:replay-stations` once** (the same command
Commerce's pickup point needed): Admission keeps its own copy of the stations,
and plans drawn before it existed fill it from that run. It is idempotent.

It works **online only**: there is no offline queue for handovers, a tablet
without uplink says so and does nothing, and nothing of an order is stored on
the device (the sheet holds it in memory and drops it for the next guest, on
close and when the screen is hidden). A pickup QR scanned at a device that is
not a pickup point shows a red "pickup code" screen and is never buffered as a
ticket scan. Lookup and handover are `POST /api/entrance/pickups/lookup` and
`/hand-over` (the code never sits in a URL or an access log), share a budget of
60 a minute per device (`admission-entrance-pickup`), and answer `no-store`. A
handover resent after a lost answer, or sent by a second tablet on the same
order, is refused as "changed in the meantime" with the order as it stands, so
goods never go out twice.

The audit log holds `admission.entrance-pickup-lookup` for every lookup
(device, checkpoint, event, name tag, found yes/no — never the code) and
Commerce's `commerce.order-line.handed-over` per line handed over, with
`via: entrance_device`, the device id and the name tag: a crew member named on
the tablet is the actor, otherwise `admission:entrance-device` with the free
text in the context. Handovers count on the existing
`konventix_pickup_lines_total` like the console's.

**Privacy paperwork:** the lookup shows the buyer's name on the tablet's screen
as a hint (D-COM-23; whoever shows the code collects). Add it to the record of
processing activities beside the door search above: names on screen, online
only, never stored on the device, every lookup audited.

### Label stations — badge labels at the entrance (0.38.0, #655, ADR-0098)

A visitor's badge label is printed at a **label station**: a Raspberry Pi with a
Dymo LabelWriter 550 (label 101 x 54 mm, Dymo 99014; the 550 only takes genuine
labels, it reads a chip in the roll). Konventix never connects to the Pi: the
station asks Konventix for work. The client is not in this repository; it lives
in `konventix/label-station` (setup, CUPS and the Dymo driver, systemd unit,
versions). Here is the server side.

**Rollout, once per instance after 0.38.0** (dev, staging, prod; both are
idempotent):

```
vendor/bin/sail artisan identity:replay-profiles
vendor/bin/sail artisan media:regenerate-variants --only=w640,w1280,w1920
```

`identity:replay-profiles` fills Admission's copy of the holders' social
handles (`Person.social_links`), which the label shows; without it the label
leaves the handles out for people who had a profile before the release. The
media backfill is described under
[Responsive image variants](#responsive-image-variants--run-the-backfill-once-per-instance-after-0380-653-ap2).
No other post-deploy step is needed; the migrations of Admission and Community
are additive, and the contact event's read-model columns are backfilled in the
migration.

**Enrolling a station.** Console, event, **Entrance**, tab **Label stations**,
**Add station** (needs `manage-checkpoints`, held by the Einlass role). Give it
a label, where it stands (whole event, a checkpoint for all lanes, or a lane),
the rotation (90 degrees for the LabelWriter 550) and an optional "valid
until". The token (`kls_...`) and the address are shown **once**; they go into
the client's configuration on the Pi. Only a SHA-256 hash is stored, so a lost
token cannot be read back: revoke the station and enrol a new one. A revoked,
expired or unknown token answers 401. A station's token can only fetch and
acknowledge the jobs of that station and load their labels; it reaches nothing
else, and an entrance device's token cannot call this API. Enrolling, revoking,
moving a station and the print switch are audited
(`admission.label-station.{enrolled,revoked,placed,print-on-check-in-changed}`),
never with the token.

**Jobs.** A job is `pending`, then `fetched`, then `printed` or `failed`. A
fetched job that is not acknowledged within 60 seconds is delivered again.
A `pending` or `fetched` job older than 30 minutes becomes `expired` (also
when read), `admission:expire-label-jobs` runs every minute, and jobs are
deleted after 30 days. Only the job is stored (admission, station, kind
`first`, `reprint` or `test`, status, times); the rendered label never is.
Personal data reaches a station only through a job it fetches, and only the
fields the holder switched on.

**Looking at a station.** The tab shows, per station, where it stands, "Print
on check-in", when it was last seen, the **Printer** column (state, client
version and time of the last report; "Unknown" for a client that never
reported, such as one older than 0.38.1), open and failed jobs. A red warning
appears when open jobs wait while the printer reports `stopped` or the station
was not seen for three minutes. Metrics: counter
`admission_label_jobs_total{brand,outcome=printed|failed}`, gauges
`admission_label_jobs_open{brand}` and
`admission_label_stations_stalled{brand,reason=printer_stopped|not_seen}`, on
the sale dashboard's "Label stations" row. The alert is
[KonventixLabelStationStalled](#konventixlabelstationstalled).

**Which station gets a label.** Station, lane and checkpoint are described in
the guide ([Badges at the entrance](guide/en/10-badges-at-the-entrance.md)).
Operationally: a label never moves to a printer of another lane or of the whole
event because its own printer is down; it waits at its own, visible as an open
job. Moving a stuck label means a reprint at another station from the ticket
page or the attendee list.

**API contract.** `/api/label-station/` with `ping`, `jobs`, `jobs/{id}/label.png`,
`jobs/{id}/ack`, `jobs/{id}/fail` and `status`. The `station` object carries
`api_version` (1). Fields are only added within a version; a change that breaks
a client raises it.

### Badges and labels by rule — the step after the deploy (0.43.x, #759, ADR-0105)

Who gets a **label** and who gets an **A6 badge**, and which label fields appear,
is decided by rules: per brand (the operator only, a card on the brand page), per
event and per ticket type (brand users with `admission.manage-badge-rules`, the
Einlass tab **Badges and labels**). The A6 is an uploaded two-page PDF.

**What the deploy changes: nothing a person sees.** The migrations are additive
(`admission_badge_rules`; `medium` and `route` on `badge_issuances`, whose
`badge_template_id` becomes `document_media_id`; `medium` on `admission_label_jobs`
with the one-live-first-job index now per medium; `prints` on
`admission_label_stations`). The old console badge, its route and its seeded
templates are removed; the `badge_templates` table stays, unread, until a later
release. Old label station clients (up to 1.2.0) keep working: they never say they
print A6, so they never get an A6 job, and `api_version` stays 1.

**The switch.** `ADMISSION_BADGES_WITHOUT_RULES` (config
`admission.badges.without_rules`) says what a brand with **no saved badge rules**
does:

- `today` (the default): every holder gets a label at the first check-in and the
  ticket page shows its label section, exactly as before. The A6 is off.
- `off` (D-BDG-17): no label and no A6 until the brand's rules are saved. The brand
  card, the Einlass tab and the Label stations tab say so; the Label stations tab
  warns when the rules give no ticket of an event a label.

The brand's rules count as saved once the operator presses **Save** on the card
(it is pre-filled with the old defaults: username, seat, ticket type and QR as a
choice, on; name and handles as a choice, off). **Order for production:** deploy
with `today`, save the brand's rules on the card (and upload the A6 PDF if the A6 is
wanted), check the ticket page and a test check-in, and only then set
`ADMISSION_BADGES_WITHOUT_RULES=off` in the fleet values if the operator wants
D-BDG-17. Setting `off` before saving the rules stops printing at the door.

**After the deploy, once:** `permissions:sync` (the new capability
`admission.manage-badge-rules` reaches the Entrance Desk role). No backfill.

**The A6 PDF.** Upload on the brand card, or per event. Two pages, A6 (105 x 148 mm),
upright or landscape, both turned the same way. The free FPDI parser cannot read a
PDF with compressed cross-reference streams: the upload then says "save it again as
PDF 1.4". Off production (`APP_ENV` other than production) every copy carries a red
TESTSYSTEM mark; the file is never stored with personal data and copies are made per
request. `setasign/fpdi` is a direct requirement (`^2.6`, locked 2.6.9).

**A6 at the entrance** needs a station whose client reports `prints` with `a6`
through `POST /api/label-station/status`. There is no such client yet
(konventix/label-station#9); until there is, use the routes download and batch.

**The door display.** The entrance feed carries `badge_handouts` (null until the
brand has a rule). Cached bundles ignore the key; the new bundle keeps what it has
when the feed lacks it. See the precache check in CI (`contrib/check-entrance-precache.mjs`).

**Metrics.** `admission_badges_issued_total{brand,medium,route,reprint}`, on the sale
dashboard's "Badges and labels" row. There is no alert for "the rules print
nothing": it is a state the operator chose, and the console says so.

**Audit entries.** `admission.badge-rules-saved`, `admission.badge-pdf-set`,
`admission.badge-pdf-removed`, `admission.a6-batch-printed`, `admission.label-batch-requested`,
`admission.a6-printed-against-rule`, and `against_rule` on
`admission.label-station.reprint-requested` (the console printed what the rules
would not have given).

### Linking existing orders to their event — the post-deploy step for 0.23.3

The 0.23.3 migration adds `orders.event_id` and its index only; it moves no
data, so the deploy stays short on a large `orders` table. Run
`vendor/bin/sail artisan registration:announce-standing` **first** (it fills
Commerce's `commerce_registration_events` read model for registrations that
predate it), then
`vendor/bin/sail artisan commerce:backfill-order-events` once after the deploy
(`--chunk=500` sets the batch size). It reads only Commerce's own registration
order lines (`settles_ref`, resolved through the `commerce_registration_events` read model) and writes in id-ordered chunks, one
update per event, so no statement locks more than a chunk. It is safe to
re-run: it only fills orders whose `event_id` is still empty. Orders whose
lines predate the binding context, product-only orders and multi-event orders
stay without an event, by design (#359). Until it has run, the event
dashboard's open-payment links list nothing for old orders.

### Backfilling the ticket's read models

Two commands, safe to re-run, neither one specific to a single event:

- `vendor/bin/sail artisan registration:announce-ownership` — re-emits the
  narrow `RegistrationOwnershipAnnounced` event for every existing
  registration, so `admissions.buyer_user_id` is populated for admissions
  issued before this feature shipped. Never re-sends a confirmation mail:
  that is exactly why this is its own event and not a replay of
  `RegistrationConfirmed`.
- `vendor/bin/sail artisan event:replay-details` — re-emits
  `EventRescheduled`, `EventDetailsUpdated` and, since this feature,
  `VenueAssigned` for each event's primary venue, so Admission's
  `admission_event_summaries` and Registration's
  `registration_event_summaries` both pick up a name, a schedule and a
  venue for events created before the two read models existed. Run it again
  after backfilling a venue onto an event that predates this deploy — the
  command does not run itself. Since 0.23.3 (#378) it re-emits every venue
  of the event (primary last), which also fills Resources'
  `resource_event_venues` — run it once after deploying that migration, or
  the plan dialog offers no venue for events whose venues were assigned
  earlier. The run also closes each event with `EventVenuesReplayed`, so
  Resources drops venue rows of that event the run did not re-emit (a missed
  unassignment, #452). Since #292 the same run also carries each
  event's `banner_media_id` into both summaries.
  Since 0.9.0 the run also re-emits `EventDaysChanged` with each event's
  current day set, which fills Admission's `entrance_event_profiles.days`
  and Agenda's `agenda_event_summaries.days` for events that predate those
  read models; and it takes `--with-state`, which re-emits each event's
  current lifecycle event — the extra step Agenda's programme needs. See
  **Programme**.
  Since 0.35.1 (D-ADM-10, ADR-0092) it is also the rollout step of Admission's
  `admission_event_summaries.closed_at`: the stamp that locks a ticket's
  holder changes for the buyer once the event is concluded, archived or
  cancelled. Run `event:replay-details --with-state` once after the deploy
  that brings the column (staging and production: the `kubectl exec` form of
  this file) — until it has run, events that were already over stay open for
  self-service. The run announces only the state an event is in now, and
  Admission's handlers keep the first stamp, so archived alone closes and a
  repeat moves nothing. An event that is only `published` is not closed by
  the replay, however long ago it ended: conclude it in the console (start,
  then conclude).
  The run also fills Competition's `competition_event_summaries` — the
  slug and name the public tournament pages resolve by (`EventDetailsUpdated`)
  and the lifecycle state that decides whether they are public at all (only
  `published`, `running` and `concluded` are, Agenda's rule). The state comes
  only with `--with-state`, so run `event:replay-details --with-state` once
  after the deploy that brings the table: until then
  `/events/{slug}/tournaments` and every page under it answer 404 for an event
  created before that deploy. Competition's handler for the seven lifecycle
  events is an idempotent upsert of the state column and nothing else, which
  is what `--with-state` requires of every listener on them.
  Since the event sponsors release (0.14.0) the run also fills Sponsoring's
  `sponsoring_event_summaries` (name, zone, start and end — no state, so
  `--with-state` changes nothing for it); see **Sponsors**.
- `vendor/bin/sail artisan admission:announce-ownership` — re-emits the
  narrow `AdmissionOwnershipAnnounced` event for every admission (#292), so
  Resources' `resource_admissions` read model — who holds and who bought
  each ticket, which the per-ticket seat picker authorises on — is
  populated for admissions issued before that table existed. Only a
  projection listens; never a replay of `AdmissionIssued`, which would
  count every admission on the dashboards a second time. Run it once after
  the deploy that brings the table, after `event:replay-details`.
  Since 0.23.3 (#360) the announcement also carries the ticket reference and
  issue time, and Commerce's `commerce_issued_admissions` (what the POS page
  polls for the ticket after a booking) is filled from it too; revoked or
  expired admissions are dropped. Run it once after the 0.23.3 deploy; only
  tickets issued before it need it, newly issued ones arrive by event.

For an event created before `entrance_event_profiles` shipped
(`2026_08_12_170000`), "fills `entrance_event_profiles.days`" understates
what `event:replay-details` does: such an event has no profile row at all —
`CreateEvent` emits `EventReentryPolicyChanged` at creation, so every event
created since that migration already has one, and the replay only completes
its `days` column — and for it the replay's `EventDaysChanged` **creates**
the row. If that event also has `event_days` rows, the new profile changes
what the door does in both directions: it newly rejects a scan on a date
outside the event's calendar as `OutsideEventDay`, where it was silently
accepted before, and it fixes the opposite bug — every day-scoped ticket at
that event had been rejected `NotValidOnThisDay`, because a missing profile
always resolved to no day. Both are D-ADM-04's intended semantics, not a
regression, but they are a door-behaviour change nonetheless. Run
`event:replay-details` before an event's doors open, never during one, for
any event old enough to be missing this row.

### Backfilling the attendee list's seats — the post-deploy step for #103

The attendee list's seat column, sort and seat-category filter read
Admission's `admission_seats` (a place bound to a ticket) and
`admission_registration_seats` (a place a registration holds without a ticket
binding: picked before the binding existed, or a "+1 Tisch" extra), both
projected from Resources' booking events. Seats placed before the second
table existed, and the seat category's name on older rows, arrive with:

```
vendor/bin/sail artisan resources:replay-seats            # every confirmed booking
vendor/bin/sail artisan resources:replay-seats --event=EVENT_ULID
```

It announces each confirmed booking as `ResourceBookingStanding`, never as
`ResourceBookingConfirmed`: that event's metrics listener would count every
seat a second time. Held, expired and released bookings are not announced.
Safe to re-run (both projections upsert); run it once after the deploy that
brings the table, cluster form as for the other backfills.

### Backfilling the plan view's seat overlays — the post-deploy step for 0.34.0 (F3d)

The organiser's plan view can write the occupant's team and competition status
on each seat (D-RES-05). It reads Resources' own copies of the competitions and
their entries (`resource_competitions`, `resource_competition_entrants`),
projected from Competition's events; competitions and entries made before the
deploy that brings the tables are not in them. Two commands fill them, both
safe to re-run, only projections listen:

```
vendor/bin/sail artisan competition:announce-competitions   # names and status
vendor/bin/sail artisan competition:announce-entrants       # teams, rosters, state
kubectl --context rancher -n konventix exec <web pod> -- php artisan competition:announce-competitions
kubectl --context rancher -n konventix exec <web pod> -- php artisan competition:announce-entrants
```

`competition:announce-entrants` restates every entry as `EntrantAnnounced`,
never as `EntrantRegistered`, which the metrics would count again. Until it has
run, the team and status overlays leave the seats of older entries blank; the
name overlay needs no step. A run that races a roster change can write back
what it read a moment earlier; a second run heals that.

### Backfilling the gallery's event names — the post-deploy step for 0.19.0

0.19.0 adds `gallery_event_summaries`, the event names the gallery console's
event select reads. After the deploy, `vendor/bin/sail artisan
event:replay-details` (cluster: the `kubectl exec` form in this file) fills it
for every existing event; without it the gallery console's event select is
empty until an event is edited. Safe to re-run.

### Protecting proof images — the post-deploy step for 0.21.0

Proof images are protected media from 0.21.0 (#322, ADR-0077): `/media/{id}`
answers 404 for them, and only the two teams of a match and the desk can open
one, through Competition's own routes. Proofs uploaded before that are plain
library media. **Every deploy runs `competition:protect-proofs`**, from
`konventix:migrate` after `themes:backfill`: it restricts every media id a
report or a score entry references and moves the file under the protected key
prefix, so neither `/media/{id}` nor a public bucket's old key serves it any
more. It is idempotent and quick on a second run (one `exists()` per old key
and item: an item that is already protected is still checked for a public copy
at its old keys, which a delete that failed or was interrupted leaves behind,
and that copy is removed). A proof that cannot be moved or cleaned up is
reported (`Protected n proof image(s).` followed by a warning), logged by media
id only, and tried again on the next run, so on the next deploy; the command
never fails the deploy, not even when it cannot read the references at all. A
referenced item that another module has claimed (a gallery image attached as a
proof by id) is not touched: the command skips it, warns with the count and
logs its media id. A referenced item whose stored type is not an image (jpeg,
png, gif, webp) is restricted so `/media/{id}` answers 404, but not moved, and
the proof routes answer 404 for it too; the command warns with the count and
logs its media id, and someone has to look at it by hand. With
`AUTO_MIGRATE=false`, run it by hand after the migrations:

    vendor/bin/sail artisan competition:protect-proofs
    kubectl --context rancher -n konventix exec <web pod> -- php artisan competition:protect-proofs

Until it has run, an old proof is still fetchable by its ULID. New proofs need
no step. A proof an uploader attached to nothing stays as an unreferenced
protected item until its uploader is erased: erasure removes a person's loose
proof uploads along with the proofs they filed. The time-based sweep for the
rest is #426.

### Backfilling Competition's linked accounts — the post-deploy step for 0.9.0

A discipline can require a linked Steam account of everyone who enters or
joins a team (`disciplines.requires_linked_provider`, competition design
§5.6). Competition checks this against its own read model,
`competition_linked_identities`, which is projected from Identity's
`SocialIdentityLinked` and `SocialIdentityUnlinked`. A person who linked
Steam before that table existed is not in it, and the rule refuses them as
unlinked. One command fixes that, and it is safe to re-run:

- `vendor/bin/sail artisan identity:announce-social-identities` — re-emits
  the narrow `SocialIdentityAnnounced` for every linked identity, carrying
  the user, the provider and Identity's stored link time. Only a projection
  listens. It is never a replay of `SocialIdentityLinked`: that event is
  auditable, and replaying it would write one false "a Steam account was
  linked" entry per identity into the audit trail.

**None of these backfills can bring an erased person back** (#336).
Competition keeps a person's `ParticipantProfile` row as a tombstone rather
than deleting it on erasure (`anonymized_at` set, name and username scrubbed),
and `registration:announce-standing` and `admission:announce-ownership` — the
two backfills below that restate a registrant or a holder by ULID — check the
tombstone before writing that id into eligibility or door presence again, so
running either one after somebody was erased no longer resurrects their name,
their entry or their door scan.

It joins the manual post-rollout backfills, which are now
`identity:replay-profiles`, `event:replay-details`,
`registration:announce-ownership`, `registration:announce-standing`
(competition eligibility for registrations written without events, such as
the hand-run Eventula import, and since 0.9.1 Admission's
`admission_registration_summaries`: the attendee list's ticket type and
registration status; **run it once after the 0.9.1 deploy**, because until it
has run, a ticket issued before 0.9.1 shows no type and no status in the
list; and since 0.23.3 Commerce's `commerce_registration_events`, which
`commerce:backfill-order-events` needs), `admission:announce-ownership` (door presence, and since
#330 the ticket half of the competition gate),
`identity:announce-social-identities`, `agenda:announce-items` (#364;
`competition_pauses` from flagged programme items, and the tournament
programme's projected end — see **Turning tournaments on** and
**Tournaments in the programme**) and, since 0.9.1,
`competition:announce-competitions` (the programme's tournaments; **run it
once after the 0.9.1 deploy**, see **Tournaments in the programme**). On the
cluster:

    kubectl --context rancher -n konventix exec <web pod> -- php artisan identity:announce-social-identities
    kubectl --context rancher -n konventix exec <web pod> -- php artisan competition:announce-competitions

Run it once after the deploy that brings the table. The projection is not
per brand and not gated on the module, so a brand that switches
`competition` on later needs no second run: every link made since the
deploy is already there. Until the first run, a Steam requirement refuses
people who have in fact linked Steam, and the refusal sends them to their
*Linked accounts* settings page, where they already see Steam as linked.
Unlinking and re-linking there also repairs a single account.

### Turning tournaments on — what Competition needs after a deploy or an enable

Competition reads other modules only through its own read models (ADR-0004),
so a brand that switches `competition` on, or a deploy that brings one of
those tables, finds them empty for everything that happened before. Eight of
the post-rollout backfills fill them. All eight are safe to re-run; six of
them listen to a projection, and `competition:board-backfill-plans` and
`competition:lock-entry-tickets` below are the exceptions — they write
Competition's own rows (and ask Admission for locks) directly:

- `registration:announce-standing` fills `competition_eligible_registrations`.
  **Since 0.34.0 (D-CMP-40) that table is no longer the §5.1 gate**: entering,
  joining and being added need a ticket in the person's own name, which
  Admission answers itself through Platform's `TicketHolding` (ADR-0085),
  and a confirmed registration alone opens nothing. The projection is still maintained until it is
  dropped, so this run changes nothing a person can do in Competition. Run it
  **after any import that writes registrations directly**, which includes the
  hand-run Eventula migration, and once after the 0.9.1 deploy: it also fills Admission's
  `admission_registration_summaries`, the attendee list's ticket type and
  registration status (#329), and a ticket issued before 0.9.1 shows neither
  until it has run.

- `event:replay-details --with-state` fills `competition_event_summaries`:
  each event's slug and name, and its lifecycle state. The state comes only
  with `--with-state`. Until it has run, `/events/{slug}/tournaments` and
  every page under it answer 404 for an event created before the table
  existed, because a tournament page is public only for a `published`,
  `running` or `concluded` event (see **Backfilling the ticket's read
  models**). Since the Competition Board (#362) it also fills the event's
  start and end on `competition_event_summaries`; until it has run the board
  has no event window and shows no slack for an event created before the
  deploy.
- Since 0.34.0 (F5c), `event:replay-details --with-state` also fills Commerce's
  `commerce_event_schedules` — each event's name, start, zone and whether it
  was cancelled — which `commerce:remind-pickups` reads to send the
  day-before pickup reminder. Until it has run, an event created before the
  deploy has no row and its guests get no reminder (their pickup-code mail,
  sent when they paid, is unaffected); `--with-state` carries the
  cancellation, so a cancelled event is not reminded about. The same rows
  bound a bank transfer for goods collected at the event (D-COM-35, #597):
  until the replay has run, such goods of an event created before the deploy
  are offered no bank transfer at all — only the methods that settle at
  once — because Commerce cannot promise a due day before an event whose
  start it does not know.
- Since 0.21.0, `event:replay-details --with-state` also fills Community's
  `community_event_summaries`. The 0.21.0 migration backfills it once from
  `events`, but an event inserted directly afterwards (the hand-run Eventula
  import, a seeder) has no row: its shoutbox and event room answer 404 until
  a replay or the event's first admission adds it. Run
  `event:replay-details --with-state` after any direct import.
- `competition:board-backfill-plans` gives every stage older than the
  Competition Board (#362) its plan row. Once after the deploy; safe to
  re-run. Until it has run the board uses the format's defaults for such a
  stage and a plan edit creates the row. Run it after `event:replay-details
  --with-state` above: the board needs the event's window before it needs a
  stage's plan.
- `identity:announce-social-identities` fills
  `competition_linked_identities`, which a discipline's Steam requirement is
  checked against (see **Backfilling Competition's linked accounts**). Once
  after the deploy that brings the table is enough: the projection is not
  gated, so enabling the module later needs no second run.
- `admission:announce-ownership` fills `competition_admission_presence`, the
  door presence that `requires_event_check_in` checks. The door listeners are
  gated on the brand, so admissions issued or claimed while `competition` was
  off for it are missing until this runs. **Since 0.34.0 the §5.1 gate does
  not read it** (ADR-0085: Competition asks Admission through Platform's
  `TicketHolding`, so a ticket claimed while the module was off lets its
  holder enter at once), but until it runs after an enable such a holder is
  not found by the desk's person search. It also restates each ticket's
  short reference (`ticket_reference`), which the demand export prints, and
  its buyer (`buyer_user_id`, D-CMP-49), which the signup page and the join
  form need to offer a buyer "Dieses Ticket mir zuweisen"; a ticket projected
  before 0.34.0 has neither until this has run. Run it after
  **every** enable of `competition`, including a re-enable: a revocation or
  an unassignment heard while the module was off never reached the table,
  and an announced `revoked` deletes the stale row. The table and its
  listeners came with 0.9.0 and #330 adds neither, so for a brand that has
  had `competition` on since the 0.9.0 backfill every claim and revocation
  has been heard live, and the run after the 0.9.1 deploy changes nothing
  there. It is idempotent and it runs with the rest of the list anyway: what
  it repairs is any brand switched on, or off and on, since the last run.
  To check a brand afterwards, the two counts below should match:

      select count(*) from admissions
       where brand_id = '<brand>' and holder_user_id is not null and state <> 'revoked';
      select count(*) from competition_admission_presence
       where brand_id = '<brand>' and holder_user_id is not null;
- `competition:lock-entry-tickets` locks the tickets of the players of every
  live entry that predates the ticket lock (0.34.0, D-CMP-39, ADR-0085).
  Entries made since lock their players' tickets as they are made; one from
  before has no lock, so its players could still hand the ticket on and a
  refund would not take them out of the entry. Run it **once after the
  0.34.0 deploy, after `admission:announce-ownership`**, and after every
  enable of `competition` (a lock lost while the module was off was not
  reacted to). It walks every competition that is neither finished nor
  cancelled on every brand with the module on, asks Admission for each
  player's lock under the entry, and prints per competition how many players
  hold **no valid ticket** — those are counted, never removed (D-CMP-39 takes
  out a player who *loses* a ticket, not one an older entry never asked) —
  and how many stand on two entries of one competition (an account merge
  keeps both; the first keeps the lock). The desk settles both by hand. A
  re-run asks for the same locks again, which only refreshes their wording.
  Afterwards `admission_ticket_locks_total{outcome="locked"}` on the sale
  dashboard has moved by the printed count.
- `agenda:announce-items` fills `competition_pauses` from programme items
  flagged as tournament pauses (#364). Once after the deploy; safe to re-run.
  Until it has run, an item flagged before the deploy does not pause the
  board. Run `competition:announce-competitions` (below, **Tournaments in
  the programme**) after this one, not before: since #364 it also restates a
  competition's projected end, and that end is only worth telling Agenda
  once `event:replay-details --with-state` and
  `competition:board-backfill-plans` above have given the block its start
  and the timeline its plans.
- `identity:replay-profiles` fills `competition_participant_profiles`, the
  names every tournament page and the console's person search show. Without
  it a roster renders with dashes until each person edits their profile.

**The signup clock.** The scheduler runs `competition:signup-tick` every
minute. It closes signup for every `Published` competition whose
`signup_closes_at` has passed, exactly as the console's *Close signup* does,
and announces `SignupOpened` once when a window opens. Brands with
`competition` off are skipped. A competition reopened without moving its
close date is therefore closed again within a minute: move the date first.
Safe to run by hand; a second run changes nothing.

`competition:signup-tick` (every minute) also hands a game-server result
both teams have not confirmed within the competition's window (default 10
minutes) to the desk; nothing is recorded on its own — the desk confirms or
rejects it on the competition desk (0.21.0). A pending game-server result
whose match was cancelled or closed meanwhile is dropped instead, its
`server_result_pending` entry staying on the match timeline.

Since 0.34.0 the same tick sends the **signup reminder** (D-CMP-43): a
`Published` competition whose signup is open and closes within 24 hours gets
one mail to the captains of its incomplete teams and one to the interested
who play for no team, once per competition
(`competitions.signup_reminder_sent_at`, set before any mail is queued).
Moving the close afterwards does not send it again. To send one again by hand
(an organizer asked), clear the stamp on that competition and let the next
tick run; the people are mailed a second time.

**Tickets and entries** (0.34.0, D-CMP-39, ADR-0085). A tournament entry
locks the ticket of every player on it, from the moment the person comes onto
a live entry until they leave it or the competition is finished or
cancelled. While locked, nobody can put another name on the ticket, take the
name off or send a claim link for it: the ticket manager and the console
ticket page show *Locked* with "the entry to “<tournament>”" in the brand's
language. To hand such a ticket on, the player leaves the team (or the desk
removes them, or withdraws the entry) first. A cancellation, a refund, a
quantity reduction or a released crew shift is never refused: the ticket
ends, and the player leaves the entry — a solo entry is withdrawn with
`ticket_lost`, in a team only that member goes and the team keeps its slot as
incomplete — unless they hold another valid ticket for the event, which is
locked instead. The player and, in a team, the captain get the mail
"A change to your tournament entry" (and its in-app notice) once per entry;
it is transactional, so no notification preference switches it off. Panel *Lost tickets per
hour by outcome* in the platform dashboard's Tournaments row counts them.

**The board's clock.** The scheduler runs `competition:board-tick` every
five minutes. For every running event of a brand with `competition` on it
rebuilds the competition board into the cache — the slack and stalled
gauges read that cache — and announces `CompetitionEndProjected` where a
projected end moved by more than 15 minutes. Safe to run by hand.

**Enabling Competition in the middle of an event, or door presence gone
missing: run `admission:announce-ownership` again.** Since #718 the
announcement carries each admission's earliest standing `in` scan, and
Competition restores `checked_in_at` from it (only adding a stamp or moving
it earlier, like a live scan). So a brand that switches `competition` on
after its doors opened, and an event whose queued presence job was lost
(the worker logs "Competition door presence lost after its retries"), get
their checked-in people back with one run, after the module is enabled; a
`requires_event_check_in` team no longer has to be re-scanned. The same run
repairs Commerce's refund-guard read model and the holders. It is safe to
repeat. A scan cancelled at the desk is not restored.

### Backfilling the media library's variants — the post-deploy step for 0.7.0

A variant is cut when a picture is uploaded, so every picture already in a
brand's library predates any variant invented afterwards. `ticket_banner`
(0.7.0) is the first such case: without it the ticket PDF falls back to the
original and base64-inlines the whole picture on every page, which is what
made a multi-page ticket slow. Run it once after the 0.7.0 deploy:

```
vendor/bin/sail artisan media:regenerate-variants
```

It walks the library across every brand — a console run resolves no brand
(ADR-0029), so the walk deliberately escapes the brand scope and rewrites
each row in the brand it already belongs to; it creates nothing. It is safe
to re-run: by default only the variants an item is actually missing are
cut, and a row whose map does not change is not touched at all, so a second
pass reports "Nothing to backfill" and writes no bytes. A picture too small
for a variant gets none and is skipped on every later pass too —
`ThumbnailGenerator` never upscales, and the consumers fall back to the
original.

`--brand=<ulid|slug>` narrows the walk to one brand, which is how to spread
a large library over several runs. `--only=thumb,ticket_banner` narrows it
to named variants — the flag is validated against what the generator knows,
so a typo stops the run instead of quietly backfilling nothing.
`--missing=false` re-cuts variants an item already has; that is a rewrite,
not a backfill, and it invalidates whatever a reader has cached, so it is
for a changed generator and nothing else.

### Responsive image variants — run the backfill once per instance after 0.38.0 (#653, AP2)

0.38.0 adds the width variants `w640`, `w1280` and `w1920` (webp, never
upscaled) next to `thumb` and `ticket_banner`. The event hero, the landing
page, the ticket band, the page builder's hero and the gallery previews build
a `srcset` from them (`MediaLibrary::srcsetFor()`), so a phone fetches a 640px
file instead of the original (the start page's 1.8 MB hero was its largest
paint). A picture uploaded before 0.38.0 carries none of them and keeps being
served at original size, with no `srcset`, until the backfill has run. Run it
once per instance (dev, staging, prod) after the release:

```
vendor/bin/sail artisan media:regenerate-variants --only=w640,w1280,w1920
```

It is safe on production-sized data: the walk is chunked (100 rows at a time,
ordered by id), a row is decoded once for all missing widths, and it is
idempotent — only missing variants are cut, a row whose map does not change is
not written, and a second pass reports "Nothing to backfill". It can be
interrupted and resumed, and `--brand=<ulid|slug>` spreads it over several
runs. A picture that would not fit the PHP memory limit once decoded (GD needs
about 5 bytes a pixel) is skipped instead of killing the process; it keeps its
original. Run it from a pod with a `memory_limit` of at least 512M if the
library holds camera originals. Pictures narrower than 480px get no variants
by design and are looked at again on every pass (a decode, no write).

### Uploads nobody attached — `media:prune-unattached` (0.37.0, #426)

A person can upload a protected file (a competition proof) and never attach
it; until their erasure it used to live forever. The scheduler now runs
`media:prune-unattached` daily at 03:40 (`withoutOverlapping(60)`), and it can
be run by hand:

```
vendor/bin/sail artisan media:prune-unattached --dry-run
vendor/bin/sail artisan media:prune-unattached [--days=7]
```

It deletes the database row and every stored file (original and variants) of
a media item only when all of these hold: it is `protected` (public and
library media are never touched), it is older than the grace period, it has
no `MediaUsage` row from any module, and no module that keeps the media id in
a column of its own reports it as carried (Competition's proofs, through the
`konventix.upload-references` tag; a module whose check throws counts as "carried" and
keeps the item). The grace period is `platform.media.unattached_upload_days`
(env `UNATTACHED_UPLOAD_DAYS`, default 7); `--days` overrides it for one run
and must be at least 1.

`--dry-run` prints the counts a real run would produce and deletes nothing.
Every run writes one log line (`Unattached uploads pruned.` or `... counted
(dry run).`) with `candidates`, `deleted`, `referenced`, `failed`, `grace_days`
and `dry_run`. It walks in chunks of 200, so a backlog is safe, and it is
idempotent: a second run finds nothing. A file that could not be deleted
makes the run exit with failure and logs a warning with the media id; the
row is kept and the next run retries it.

## Live hub

While an event runs, a participant who has been let in at the door gets a
**pill in the topbar** and a page at `/live` — a link to their ticket, the
event's announcements, their seat and the help dialog (design
`docs/superpowers/specs/2026-09-22-event-hub-design.md`). Access is presence,
not a permission: nobody grants it and nobody has to revoke it. It appears on
the first accepted `in` scan and goes away on its own.

The hub itself carries no ticket card and no QR (operator decision
2026-09-24, confirmed twice, #341): a scan code visible to everybody
standing around is unsafe, so `/live` offers only a plain "My ticket" link
to `/my/tickets/{admission}`, which renders the QR on its own page. Opening
the hub no longer mints an entrance token either, since nothing on it reads
the token any more — the ticket page still mints one on its own request
(#310's hub half).

Two things run it. **Admission** owns who is inside: an accepted scan writes
`admission_event_presence` and emits `ParticipantAdmitted`; the event ending,
the admission being revoked, or a once-per-day window passing emits
`ParticipantHubAccessEnded`. **Platform** owns the shell: it projects those
events into `platform_hub_access`, answers "which event is this person in"
from one cache read, and renders the page.

**The sweep.** `admission:close-presence-windows` runs **every minute**
(`withoutOverlapping()`), and it is the only thing that notices a
`once_per_day` window ending — that hour arrives by the clock, not by anything
anybody emits. If the scheduler role is down, participants of a once-per-day
event keep the hub past the day's end; nothing else breaks, and the next run
catches up (the command only touches rows that still have access, so a late
run ends each one once). The day's end is the event day's **`day_ends_at`**
(`HH:MM`, set in the days editor, empty meaning 00:00 of the following day) —
a LAN day that runs until 03:00 belongs in that field, or the hub goes dark at
midnight while the hall is still full. Events with re-entry `once_only` or
`unlimited` have no window at all and stay open until the event is concluded
or cancelled.

**Rolling the hub out while an event runs.** `admission_event_presence` only
starts filling from the moment 0.9.0 is deployed, and a pill is written by a
*scan*, not by a ticket — so a release that lands on the Saturday leaves
everybody already inside the hall without a hub, and on an `unlimited`
re-entry event they may never scan again to get one. Seed them from the scans
that already happened, once, per running event:

```
vendor/bin/sail artisan admission:replay-presence --event=EVENT_ULID --seed
```

It walks that event's **accepted** check-ins oldest first through the same
projection a live scan uses, so the rows, the day windows and the
`ParticipantAdmitted` events come out identical; a holder whose last scan was
`out` gets the hub with a grey dot, not a green one. Rejected scans and scans
that never resolved to an admission are skipped, as they were on the day. Safe
to run twice — every consumer upserts — and safe to run while the event is
live.

One thing it does that is **not** scoped by `--event` and not scoped by brand:
it finishes with one run of the window sweep, the same pass
`admission:close-presence-windows` makes every minute, so a row it rebuilt from
an earlier day does not sit there claiming access it has already lost. That
pass ends every expired window **on the deployment** and emits
`ParticipantHubAccessEnded` for each, across all brands — which is what the
scheduler would have done a minute later anyway, and is a no-op for rows
already closed. It prints no count of its own; the seed line counts scans, not
endings. If the scheduler role is healthy there is nothing here to think
about; if it has been down, expect the sweep's backlog to clear on this run.

**A participant was scanned in and has no pill.** Work down, in this order:

1. **Is the queue running?** Nothing about the hub happens on the door's own
   request: the presence projection is a queued listener that runs after the
   scan's transaction commits, deliberately, so the door can never wait on the
   hub or fail over it. A stopped or backed-up worker delays every pill by
   exactly the length of the backlog and leaves both tables below empty
   (Horizon; `KonventixQueueBacklog`).
2. **Is there a presence row?** `admission_event_presence` for that event and
   user. Queue healthy, scan accepted and still no row means the admission has
   **no holder account** (`admissions.holder_user_id` is null) — a claim link
   nobody used. There is nothing to log in to, so there is deliberately no row
   and no error; the fix is the claim, not the hub. A rejected scan writes
   nothing either.
3. **Row there, `hub_access = false`?** `access_ended_reason` says which of the
   four doors it left through: `day_ended` (the window passed — the next
   morning's scan re-opens it), `concluded`/`cancelled` (the event did), or
   `revoked` (the admission that let them in was revoked, and no other
   admission of theirs at that event survived).
4. **Row there with access, but no `platform_hub_access` row?** The two are
   written in the same job — Admission writes its row and emits
   `ParticipantAdmitted`, Platform's listener projects it there and then — so
   a presence row without a hub-access row means Platform's listener threw.
   The log has it; the job will have been retried up to three times. That is
   what the replay is for — it re-emits `ParticipantAdmitted` and
   `ParticipantPresenceChanged` from the presence rows that still have access,
   so Platform's side is rebuilt from the contract and not by hand:

   ```
   vendor/bin/sail artisan admission:replay-presence --event=EVENT_ULID
   ```

   Without `--event` it replays every admitted row on the deployment, which is
   the blunt form of the same repair. Idempotent either way.
5. **Both tables right, still no pill?** It is the cache. Platform answers the
   shell from **`hub-access:{brand}:{user}`** (TTL 600s, the brand's and the
   user's ULIDs). All four Admission participant events forget that key, so a stale
   answer should be impossible — but forgetting it by hand is harmless and
   settles the question:
   `vendor/bin/sail artisan tinker --execute 'Cache::forget("hub-access:BRAND_ULID:USER_ULID");'`

**A pill that will not go away.** The inverse, and the one worth knowing by
name: the event is over — or the admission was revoked, or the day ended — and
the participant still has the pill and still reaches `/live`.

1. **Is Admission's row closed?** `admission_event_presence` for that event and
   user. `hub_access = false` there but a `platform_hub_access` row still
   standing means the ending was decided and never announced, or announced and
   never projected: Admission's side is right and Platform's is stale.
2. **Both rows still open?** Then nothing decided the ending. For a
   `once_per_day` window that is the scheduler (see **The sweep** above); for a
   concluded or cancelled event it is the queued listener on Event's own event,
   the same chain as step 1 of the previous list.
3. **The repair either way is the projection, not the row.** Deciding an ending
   twice is safe — the presence row carries what has actually been announced,
   so a second pass emits once and only for what is genuinely outstanding:

   ```
   vendor/bin/sail artisan admission:close-presence-windows
   ```

   for a window that should have closed, and for anything else the event's own
   close path. Do **not** delete the `platform_hub_access` row by hand; it comes
   back on the next admission and the presence row still says access was never
   ended.
4. **Green dot on somebody who left?** That is `on_site`, a badge and never a
   gate. `ParticipantAdmitted` asserts it true by definition and the presence
   event that follows corrects it, so a redelivered admission can flip it back
   for as long as it takes the next presence event to arrive. A check-out scan,
   or `admission:replay-presence --event=EVENT_ULID`, settles it.

**A layout change did not apply.** The operator's composition per event —
card order, hidden cards, and the "Startseite wird zum Hub" switch — is saved
in Event (`admin/events/{event}/hub`, capability `event.update-event`) and
projected into Platform's `platform_hub_layouts` on `EventHubLayoutChanged`.
The page reads it through **`hub-layout:{event}`** (TTL 600s), forgotten on
every save. A card that is registered but not in a saved layout is appended
and visible, so a newly deployed module's card appears without anyone
touching the page; a key in a layout that no module registers any more is
dropped silently.

**The home switch.** With "Startseite wird zum Hub" on, a signed-in admitted
member's `/` *is* the hub. Guests and members nobody admitted see the ordinary
home page and pay no hub query for it, and `/home` always serves the plain
brand home — that is the URL to hand someone who needs to see the public page
while the switch is on.

**What to watch.** `konventix_platform_hub_views_total{brand}` counts hub
renders (both routes) — on event day it should move; flat while people are
being scanned in points at the chain above.
`konventix_platform_hub_card_failures_total{brand,module}` counts
contributions whose payload threw and were dropped: the page still renders,
minus that card, and the module label says whose it was. Anything above zero
means a participant is looking at a gap — the matching `Log::error` names the
card key, and `KonventixErrorsLogged` is what pages for it. Admission's side
is `konventix_admission_hub_access_total{brand,outcome}`, with `outcome`
`admitted` or one of the four end reasons.

**The console has its own, unrelated pill** (#342): the operator-console
header shows a `Live: {name}` pill for every event in `running` state across
any of the operator's brands, linking to that event's dashboard — sourced
from Event's own contribution to `ConsoleEventSources::runningFor()`, never
from `platform_hub_access`.

## Programme

The event's timetable (`app-modules/agenda`, design
`docs/superpowers/specs/2026-09-23-timetable-design.md`). An organizer
composes it in the console at `admin/events/{event}/agenda` with the
capability `agenda.manage-agenda`; everybody else reads it at
`/events/{slug}/programm`, with no account and no ticket. The module is
gateable, so a brand that has not switched `agenda` on has no programme at
all: no public page, no editor, no hub card, and nothing logged about any of
them.

**The public page holds no cache and is brand-scoped.** Every request builds
the grid from `agenda_items` for the brand the host resolved to, so a change
in the editor is on the page on the next reload — there is no cache to bust
and no warm-up step after a deploy. The flip side is that it is a database
read per view; it is a plain indexed query per event day and has no fan-out,
but it is worth knowing before a link goes into a newsletter.

**What to watch.** `konventix_agenda_items_published_total{brand}` on the
Platform dashboard ("Programme items published") counts items that became
publicly visible — one increment per item, never for a re-publish, so it is
items and not button presses. There is **no alert on it, on purpose**: a
programme that is empty, or that has not moved for weeks, is a brand still
planning, which is most of an event's life. An empty programme is not an
incident, and the page renders an empty state rather than an error. What
*would* be an incident shows up elsewhere: a throwing hub card is
`konventix_platform_hub_card_failures_total{module="agenda"}` (see **Live
hub**), and a 500 on the public page is `KonventixHttp5xxRate`.

### Turning the programme on for an event that already exists

Agenda keeps its own read model of each event — `agenda_event_summaries`,
holding the slug the public URL resolves by, the name, the timezone, the day
set and the **lifecycle state** — projected from Event's contract events
(ADR-0004: Agenda may not read Event's tables). An event that was created
before this module shipped has emitted none of those since, so after the
deploy its row is missing, and a row built by a replay that carries no day
set has `days` `NULL` while its `state` is `null` too. Both gaps are
visible, and they look nothing alike. A `null` state is "nobody has told us
yet", which the public page refuses: the editor works, the organizer
publishes items, and `/events/{slug}/programm` answers **404** for a
published event whose programme plainly exists. A `NULL` day set is worse to
diagnose, because the page answers **200** — the programme is built day by
day, so with no days there are no rows, and the reader gets "Für diese
Veranstaltung ist noch kein Programm veröffentlicht." over a programme in
which every item is published. Either stays that way until somebody touches
the event again in Event's console.

So after activating `agenda` for a brand whose events predate it, run:

```
vendor/bin/sail artisan event:replay-details --with-state
```

That run backfills the slug, the name, the timezone, the venue **and the day
set**: `EventDaysChanged` is re-emitted for every event from its current
`event_days` rows, with no flag, because it carries the complete current set
rather than a transition — the same reason the schedule and the details need
none. Admission's `entrance_event_profiles.days` is filled by the same
event, so a door of a pre-existing event gets its day calendar out of this
run too, and an event with no days emits the empty set, which is its true
current value.

`--with-state` is what the *state* needs, and it is the flag that closes the
404: it re-emits the **one** lifecycle event that says what state each event
is in now — `EventAnnounced`, `EventPublished`, `EventStarted`,
`EventConcluded`, `EventCancelled` or `EventArchived` — never the path that
led there, and nothing at all for a draft, which has no lifecycle event and
needs none. The stored timestamps (published, cancelled, concluded,
archived) are replayed exactly; `Announced` and `Running` keep no timestamp
column anywhere, so those two fall back to the row's `updated_at`, which no
consumer reads for anything but display.

`EventDaysChanged` was held to the same standard before it joined the
unflagged three: it has exactly two registered listeners — Agenda's
`ProjectEventSummary::handleDaysChanged()` and Admission's
`ProjectEventDaysOnEventDaysChanged` → `ProjectEntranceEventProfile::days()`
— and both replace their own copy of the day set outright, so a second pass
writes the same row. It implements no `AuditableEvent`, so Compliance's
wildcard subscriber ignores it, and no metric is recorded on it. **A new
listener on `EventDaysChanged` owes the same check**, exactly as one on the
seven lifecycle events does.

Safe to re-run, and safe with the flag: every listener registered on those
seven events was checked for idempotency before the option existed —
Agenda's and Registration's projections (the latter only fills
`public_since` `whereNull`), Compliance's `StartRetentionClock`
(`updateOrCreate` on the event id, with the event's own `concluded_at`), and
Admission's `EndHubAccessOnEventClosed`, whose sweep skips every presence
row that is already settled and therefore emits nothing on a second pass,
and Community's `CloseRoomOnEventClosed` (added with the shoutbox, on
`EventConcluded` and `EventCancelled`), which closes only a room whose
`closed_at` is still empty, from the event's own `concluded_at` or
`cancelled_at`, so a replay never moves the retention clock. Compliance's wildcard audit listener ignores all seven: none of them
implements `AuditableEvent`. **Adding a listener to one of those seven
events puts it on this list** — if it is not idempotent, this flag stops
being safe and the note belongs here.

Without the flag the command touches no lifecycle state and is still the
right one for the ticket read models (see **Backfilling the ticket's read
models**), which now get the day set out of the same run.

### The desk's chat inbox

Console → a competition's desk → **Chat inbox**
(`/admin/competitions/{competition}/chat`, `competition.record-results` or
`community.moderate-community`; the brand needs `community` on). The
competition room first, then every match room — live, scheduled, pending,
finished — with the last line, unread count and **Waiting for the desk**
when a team wrote and nobody from the desk answered for three minutes.
Filters: Playing now, Waiting, Unread, Every room. The right-hand panel
is the room itself: write as the desk (shown with the "Tournament
desk" badge, German "Turnierleitung", and as `[Orga]` in a live CS2
server), remove a line with a reason, mute its author, lock or unlock the
room. A game-server result waiting for the desk is confirmed or rejected
here or on the desk. The list follows pings on
`competition-desk.{competitionId}` (operator Reverb app) and polls every
15 seconds without them; the open room polls on its own every 15 seconds,
because the console cannot join a brand's room channels.

### Tournaments in the programme

Since 0.9.1 (#331) an organizer can put the event's tournaments into the
programme. The editor at `admin/events/{event}/agenda` has a
*Competitions* panel listing every publicly announced competition of the
event. The organizer ticks the ones the programme shows, picks a track for
each and orders them. That selection is the only thing Agenda writes:
Competition does not know it is being displayed.

**Competition owns the time.** A selected tournament appears at the start
set in Competition's console, as an open-ended block marked "Turnier",
linked to the tournament's page while `competition` is on for the brand.
The panel shows the start read-only, and a tournament without one is
selectable but stays off the programme until it gets a time. Moving the
start in Competition moves the block, and cancelling it strikes the block
through. Neither needs anyone to touch the editor.

**Unpublish and republish.** Unpublishing a tournament in Competition
removes its block. The organizer's selection is kept and shows in the panel
as *withdrawn*. Republishing brings the block back under the same track and
in the same place. A withdrawn row goes only when the organizer removes it.

**A rename or an event move is not propagated.** Renaming or re-slugging an
announced tournament, or moving it to another event, emits no contract
event (#332). The block keeps the old name, or links to the old slug and
404s, and a tournament moved away stays in the old event's programme.
After the repair a moved tournament leaves the old event's programme, and
the old event's panel no longer lists its selection (the repair deletes it, as
the live move does). The repair is:

    vendor/bin/sail artisan competition:announce-competitions
    kubectl --context rancher -n konventix exec <web pod> -- php artisan competition:announce-competitions

It restates every competition of every brand as it stands now, and only
Agenda's projection listens, so it is safe to re-run at any time. A run
that races a publish, an unpublish or a reschedule of the same tournament
can write back the state it read a moment earlier. Two cases are easy to
miss: a cancellation that gets overwritten (the block comes back un-struck),
and a stale restatement that brings back a block that was just withdrawn.
A second run heals all of these, so run the command twice, or in a quiet
period.
**Run it once after the 0.9.1 deploy.** Until then every tournament
published before 0.9.1 is missing from the editor's panel, because
Agenda's read model only hears tournaments published since. The projection
is not gated on `agenda`, so a brand that switches the programme on later
needs no second run.

**A projected end lost before it reached Agenda.** Since #364 (final review,
I1) publishing an already-scheduled competition announces its projected end
itself, right after Agenda's row exists, and unpublishing clears the marker
so a later republish's end is never mistaken for the one already told. A
tournament published before this fix, or an end lost some other way (the
listener failing after the marker was written), stays open-ended until
`competition:announce-competitions` runs again: the command now also
re-emits `CompetitionEndProjected` for every published competition whose end
was last told, straight from that column, bypassing the usual de-dupe. Run
it after `event:replay-details --with-state` and `agenda:announce-items` in
the replay order below — both give the block its start and the plan rows the
timeline reads, which an end is worth restating only once they are in place.

## Staffing

The crew roster (`app-modules/staffing`, GitLab #130). An organizer plans
teams and shifts in the console at `admin/events/{event}/staffing` (the
event dashboard's **Staffing** button, or the **Staffing** entry in the
console menu); the module is gateable, so a brand with `staffing` off has no
roster, no button, no menu entry and no crew section.

**Roles.** Activating the module brings two default role sets, **Staffing
Lead** (every Staffing capability: teams, shifts, assigning other people)
and **Helper** (view the roster, claim and give back one's own shifts).
They are brand roles and resolve in the admin console (#163). Activating the
module in the brand's settings materialises both for that brand; assign them
to people in the console's role management. Somebody with neither sees the
console's 403, not the roster. `permissions:sync` stays a deploy step (the
migrate hook runs it on every deploy; by hand,
`vendor/bin/sail artisan permissions:sync`), not an activation one.

**Filling the read models for existing data.** Staffing keeps its own copies
of people (`staffer_profiles`, `staffer_memberships`) and of events
(`staffing_event_summaries`), projected from Identity's and Event's events
(ADR-0004). People and events that existed before the module shipped have
emitted none of those, so the roster finds no event and the assign dialog
finds nobody. Both replays fill them and are idempotent:

```
vendor/bin/sail artisan identity:replay-profiles
vendor/bin/sail artisan event:replay-details --with-state
```

**Cancelling a shift releases its helpers.** Every accepted or offered
assignment on the shift is released with the reason `shift_cancelled`, and
a person whose last active shift this was, and who nobody added to the crew
list by hand, stops being crew and Admission revokes their crew ticket
(`RevokeCrewAdmissionOnCrewMemberRemoved`). A cancelled shift stays on the
roster, struck through, and cannot be edited or re-published; plan a new one
instead.

**The crew list (#661)** is the matrix at `admin/events/{event}/staffing/crew`:
who is crew of the event and what they do in which team, as free text. A person
on it has **one crew ticket for the whole event**: no window, no hours, valid
before the doors open, nobody told. A person put on a shift lands on the list
by themselves. Reading takes `staffing.view-roster`, writing
`staffing.manage-assignments`.

**After deploying 0.41.0, once per instance** (read-model repairs, idempotent, they send nothing):

```
vendor/bin/sail artisan admission:announce-ownership
vendor/bin/sail artisan identity:replay-profiles
```

The first fills `registration_held_tickets` with tickets issued, assigned or revoked while the rollout ran, because the migration's backfill runs once. Until then the public "Who's coming" count can be too low. The second gives holders who never bought a row in Registration's read model. Until then they are counted but not named (#682, ADR-0064 amendment). Run them straight after the deploy.

**After deploying 0.40.0, run the crew data migration, the ticket command first.**
Both commands are idempotent, safe to interrupt, say what they would do with
`--dry-run` (the real numbers, nothing written), send nothing to anybody and
delete nothing. Run the dry runs first and read the numbers.

```
vendor/bin/sail artisan admission:normalize-crew-tickets --dry-run
vendor/bin/sail artisan staffing:backfill-crew-list --dry-run
# then, without --dry-run and in this order (optionally --brand=<id> --event=<id> --chunk=<n>)
```

**The order matters for what you get to see, not for the result.** For an event
that is not over, the backfill tells Admission about each person, and Admission
collapses their duplicates on the spot, without a word in the backfill's output
(seen on staging, 2026-11-05: the backfill revoked the one duplicate, and its
dry run had not counted it). Only the ticket command names a revoked duplicate
that held a tournament lock and warns about check-ins on duplicates, so let it do
the revoking.

`staffing:backfill-crew-list` turns every accepted assignment into
a list row with a cell per team (released and declined ones make nobody crew)
and, for events that are not over, tells Admission so. `admission:normalize-crew-tickets`
clears the windows #134 gave crew tickets and, for a person with several crew
tickets of one event, keeps one and revokes the rest: the one holding a
tournament lock, else the one with a check-in, else the one whose QR code was
minted first, else the one with a printed label, else the oldest. A person who
saved the QR code of a revoked duplicate finds it refused at the door and
opens their ticket page for the code that stays; that is the one thing the
migration cannot spare them. Until the commands have run nothing breaks (old
tickets keep the window they had; a release still revokes).

**The crew section is public.** The event's landing page shows its teams and
the people on the crew list in each (and the crew in no team as one group; the
function is never shown), **only those
who allow being listed** (the profile's attendee-list opt-in) and by handle
only — never an address. A green dot marks who is on a shift right now. The
member lists are cached for 60 seconds per event (`staffing.crew.{brand}.{event}`)
and forgotten on every roster change and on a member's profile or avatar
change, so an edit shows on the next reload; the "on duty" dot is computed
per request and is exact.

## Themes

A brand's look is a theme (ADR-0074, design
`docs/superpowers/specs/2026-10-01-theme-catalogue-design.md`): colours,
shape — corners, borders and shadows for controls, surfaces and overlays —
and fonts. Every brand has its own brand theme (console: Brands › the
brand › Theme). The operator keeps a catalogue under **Themes** and a font
list under **Fonts**. A brand's **Theme settings** (on its theme page)
choose its default and the catalogue themes it offers; signed-in members
choose among those under Settings › Appearance. Guests, mails and PDFs see
the default; the console never wears a theme.

**Every deploy runs `themes:backfill`**, from `konventix:migrate` after the
migrations: every brand gets its brand theme — its pre-v3 `theme_tokens` /
`theme_tokens_dark` become a v3 document, declaring exactly what the old
inline block did — and every theme whose stored stylesheet is missing or
stale (an older compiler) is compiled again. It is idempotent and quick on
a second run. With
`AUTO_MIGRATE=false`, run both by hand before the new web pods serve:

```
vendor/bin/sail artisan migrate --force
vendor/bin/sail artisan themes:backfill
```

Until it has run, a brand page carries no theme and shows the platform
look: a brand with its own colours loses them for that window.

**Where things live.** A theme's compiled stylesheet is stored in the
database, on the theme's row (`themes.css`, named by `themes.css_hash`) —
never on the media disk or a bucket, so it needs no shared disk, no
bucket and no `storage:migrate`, and goes with its row (a deleted brand's
theme cascades). Fonts are uploads and live on `MEDIA_DISK` under
`theme-fonts/{fontId}/{hash}.woff2`. The application serves both itself
(`/theme-assets/css/{themeId}/{hash}.css`, `/theme-assets/fonts/…`) with
`Cache-Control: public, max-age=31536000, immutable`: a font has to be
same-origin with the page. A stylesheet's bytes are kept in the
application cache (`theme-css:{themeId}:{hash}`, never stale because the
hash is in the key), so only the first request after a cache flush reads
the row. A stale hash answers 404 and pages fall back to the brand
default. The server renders the stylesheet a page starts with as an
ordinary `<link>` in the head (the member's choice or the brand default),
so it blocks the first paint in every browser; a small inline script after
it handles a load error and a choice changed without a reload. Stylesheet
files an earlier development build wrote to the media disk (under
`themes/…` and `{brandId}/themes/…`) are no longer read and may be
deleted.

**CSP (#399).** The application enforces a nonce-based
Content-Security-Policy on every HTML response; `SecurityHeaders` mints a
fresh nonce per request and the two inline scripts of the root template and
every Vite tag carry it. Scripts: `'self'`, the nonce and
`'wasm-unsafe-eval'` (the door scanner's QR decoder) and `'report-sample'`
(the browser then sends the first 40 characters of a blocked script with the
report); styles keep
`'unsafe-inline'` (server-rendered `style` attributes). `img-src` allows any HTTPS host (imported Eventula content and
markdown embed pictures from anywhere; an image cannot run script, so
`CSP_EXTRA_IMG_SRC` is only needed for plain-http hosts), and `img-src` and
`media-src` add the media origin of the request's brand (its own bucket/CDN
URL from the storage settings, plus the deployment's media disk URL); the
console adds the origins of the brands the signed-in user may reach. JSON
answers get `default-src 'none'`. Pulse, Horizon, Telescope and
`/admin/health` keep only the framing/plugin/base-URI directives (their
views carry inline scripts). Violations are POSTed to `/csp-report` and
appear in the log as `csp.violation` (`disposition` `enforce` = blocked by the
enforced policy, `report` = only measured; directive, blocked-uri,
document-uri, source_file, sample, query strings stripped, the sample capped
at 64 printable characters); the browser console shows them too. A report
whose source file or blocked URI is a browser-extension URL
(`chrome-extension://`, `moz-extension://`, `safari-web-extension://`,
`safari-extension://`) is logged at info with `origin=extension` instead of
warning, so the platform drops it.
The endpoint throttles per IP in two buckets (300/min enforced, 30/min
Report-Only), so a LAN event behind one NAT address cannot starve the
enforced reports with measurement noise.

*Strict-style measurement:* `CSP_STRICT_STYLE_REPORT=true` (default off) adds
a second `Content-Security-Policy-Report-Only` header with a nonce-only
`style-src`, to measure what dropping `'unsafe-inline'` would break. Every
server-rendered `style` attribute violates it, so only 1 in
`CSP_STRICT_STYLE_SAMPLE` requests (default 20) carries it. Filter those
reports out with `disposition=report` (in `CSP_MODE=report-only` every report has that disposition).

*Rollback without a release:* set `CSP_MODE` in the chart values
(`env`/ConfigMap of the web pods) and restart them.
`CSP_MODE=report-only` reports the full policy but enforces only the old
base policy; `CSP_MODE=off` sends only the old base policy (framing,
plugins, base URI, styles, fonts). `CSP_EXTRA_SCRIPT_SRC`,
`_STYLE_SRC`, `_IMG_SRC`, `_CONNECT_SRC` and `_FRAME_SRC` append a source
to one directive when an operator needs a foreign origin. An ingress that
adds a CSP of its own must not contradict this one. After a deploy, watch
`csp.violation` for a day on staging; check the door scanner on iOS Safari,
a PSP checkout redirect, a theme switch and uploaded images.

**Fonts and licences.** The font list accepts WOFF2 files only. Whether a
font may be served from your brands' domains is a question of its licence,
and checking it is yours; Konventix never fetches fonts from a font
service. A font whose family a theme names cannot be deleted.

**Resetting members' choices.** "Reset members' theme choices" in a
brand's theme settings deletes every stored choice for that brand and
increments its generation, so every member sees the default until they
choose again. It is in the audit log as `platform.theme-choices.reset`.

**Self-healing and edge cases.**

- A theme row without a stored stylesheet (from before it moved into the
  database, until `themes:backfill` ran) is compiled on its first request
  (deterministic, same hash) and stored; a stale hash still answers 404.
  A compile that fails answers 404 and pages fall back (to the brand
  default, then to the platform look).
- Edits saved through the old release during the deploy window (or after a
  rollback to 0.15.x) only update the legacy token columns; the existing v3
  brand theme row wins on the way forward. Re-save the theme, or delete the
  brand theme row and re-run `themes:backfill`.
- Fonts: a lost font file falls back silently to the platform font stack
  (re-upload the font). `storage:migrate --purpose=theme-fonts --from=… --to=…`
  moves the font files between disks and repoints the rows (same verified
  copy, `--delete` and `--dry-run` as for media); new uploads follow
  `MEDIA_DISK`. `storage:doctor` checks every font row: it fails when a
  font's disk is no longer configured or its file is missing on the disk.
  Theme stylesheets live in the database and are not part of either command.
- S3 disks now carry a 5 s connect timeout, so a blackholed bucket endpoint
  fails fast instead of hanging the migrate Job.

## Sponsors

A brand's sponsors and each event's pick of them (`app-modules/sponsoring`,
design `docs/superpowers/specs/2026-09-30-event-sponsors-design.md`). The
module is gateable: a brand with `sponsoring` off has no Sponsors list, no
Sponsors button on the event dashboard, no hub card, no section on the event
page and no sponsor blocks. Competitions (0.23.4) work the same way: Competition › Sponsors (`admin/competitions/{competition}/sponsors`, the **Sponsors** button in the competition editor) picks and orders a competition's sponsors; the competition editor's **Prizes** section keeps its prizes, which Competition owns and shows even with Sponsoring off (then without sponsors).

**Where things are.** The console's **Sponsors** entry keeps the brand's
sponsors (name, website, a landscape logo and an optional dark one from the
media library, a Markdown description, the active switch). The event
dashboard's **Sponsors** button (`admin/events/{event}/sponsors`) picks and
orders the event's sponsors. The live hub's Sponsors card is shown, hidden
and placed per event in the hub layout editor like every other card. Page
editors find the "Sponsors" and "Sponsor Hero" blocks in the page composer.

**Page section.** The event page shows the Sponsors section after the event's
Days and Venues.

**Who sees what.** A competition's sponsors and a prize's sponsor follow the same rule for the competition's event. A sponsor a competition has chosen or a prize names cannot be deleted either. A sponsor is shown for an event while it is active, or
once the event's scheduled end has passed — so deactivating a sponsor takes
it off running and future events and leaves past ones as they were. Blocks
have no event and show active sponsors only. A sponsor an event or a page
block still uses cannot be deleted; deactivate it instead. The console's "Used on N pages" count includes draft
pages on purpose: a draft blocks deletion too.

**Roles.** Activating the module brings **Sponsor Manager** (sponsors,
event selections and read access to the media library) and **Event Sponsors** (event selections only); Brand
Admin holds both. `permissions:sync` runs from the migrate hook on every
deploy.

**After the first rollout (0.14.0), once:**

```
vendor/bin/sail artisan event:replay-details
```

In the cluster: `kubectl --context rancher -n konventix exec <web pod> -- php artisan event:replay-details`.

Sponsoring keeps its own copy of every event (`sponsoring_event_summaries`,
ADR-0004), filled from Event's events. An event created before the deploy
has emitted none of them, so until this has run its **Sponsors** page
answers 404 and its sponsors are shown as for a running event (inactive ones
hidden) even when it has ended. The run is idempotent and also refreshes the
other modules' event summaries, so do not run it during an event's doors
(see the caution under *Backfilling the ticket's read models*). Switching the module on
later needs no second run: the projection is not gated.

**After the 0.23.4 rollout, once:**

```
vendor/bin/sail artisan competition:announce-competitions
```

In the cluster: `kubectl --context rancher -n konventix exec <web pod> -- php artisan competition:announce-competitions`.

Sponsoring keeps its own copy of every competition (`sponsoring_competition_summaries`, ADR-0004), filled from Competition's events; competitions created before the deploy emitted none, so until this has run their **Sponsors** button is missing and Competition › Sponsors answers 404. The run is idempotent and also refreshes Agenda's programme read model (it is the same backfill as in *Tournaments in the programme*).

## FAQ (0.25.0)

The brand's help page (`app-modules/faq`, design
`docs/superpowers/specs/2026-10-15-faq-module-design.md`): categories and
questions with Markdown answers at `/help`, a search, and a hint on the
support form. The module is gateable: a brand with `faq` off answers 404 on
`/help`, `/faq` and the console pages, and its support form shows no hint.

**Turning it on.**

1. `Brand > Modules`: enable **FAQ** for the brand.
2. Assign the role **FAQ-Redaktion** to the people who keep the texts. It can
   create, edit, order, publish and delete categories and questions
   (`faq.manage-entries`), but it can only upload images in the editor with
   `platform.manage-media` as well; without it the image button is disabled
   with an explanation. Brand Admins have both permissions.
3. Add the footer link **Hilfe** to `/help` in the brand's footer links.
   Nothing adds it automatically, and the module has no topbar entry.

**After the Eventula migration** the old links keep working: `/help` is the
same URL, `/faq` and `/help/faq` redirect (301) to `/help` and `/help#faq`,
and `/help#<nice_name>` anchors of single questions work because the importer
kept each `nice_name` as the slug.

**Caching.** `/help` is served from the guest page cache. Every write (console,
import) bumps the scope `faq`, so a published edit is on the page for guests at
once. A search (`/help?q=`) and every request with a session cookie bypass the
cache, so members-only questions are never stored for guests. A CDN in front of
the site is not part of this; purge it separately if one is used.

**What it does not need.** No backfill after the deploy and no queue job. The
migration of the Eventula help texts is step 12 of
`docs/runbook-eventula-migration.md`.

## News and announcements

**Scheduled entries** go live within a minute of their moment through `content:publish-scheduled` (scheduler, every minute; safe to run by hand). An entry that stays *Scheduled* past its moment means the scheduler is not running, or that a run was killed mid-way and its overlap mutex is still held: the mutex expires on its own after ten minutes (`withoutOverlapping(10)`), so wait that long or run `content:publish-scheduled` by hand.

**First run after 0.21.0 (and after any scheduler outage).** Before 0.21.0 `content:publish-scheduled` ran nowhere, so every entry left *Scheduled* in the past is still waiting, and the first tick publishes all of them. An entry is announced (in-app notification and mail wave) only when its scheduled moment is at most 15 minutes ago (`PublishScheduledEntries::ANNOUNCE_WINDOW_MINUTES`); an older one is published silently, without notifying anyone, and the run writes one info log line per such entry (`Scheduled entry published without announcement`, with `entry_id` and `scheduled_for`, no content). Entries stale like this appear on `/news` with their past date. Before the first deploy, `select id, brand_id, published_at from content_entries where state = 'scheduled' and published_at < now()` shows what will go live; an editor who does not want one live unpublishes it first.

## Shoutbox

The event's wall (`app-modules/community`, design
`docs/superpowers/specs/2026-09-23-shoutbox-design.md`, ADR-0067). Admitted
participants read and post at `/live/shoutbox` and on the hub card; an
organizer with `community.moderate-community` works the desk at
`admin/events/{event}/shoutbox`. The module is gateable: a brand with
`community` off has no wall, no card, no desk, and none of Community's
listeners do anything for it.

**Retention: 30 days after the event concluded** (D-COM-05).
`EventConcluded` sets the room's `closed_at` to the conclusion instant —
and `EventCancelled` to the cancellation instant, since a cancelled event
never concludes; the wall refuses posts from then on. It is **not** left
readable for participants: the same events end their hub access
(Admission's queued `EndHubAccessOnEventClosed`), and `/live/shoutbox`
finds its room through the member's *running* event, so once that listener
has run, the page and its feed answer 404 to every participant and the hub
card is gone. Only the desk still reads a closed wall.
`community:sweep-rooms` (alias `community:sweep-shoutbox` until 0.22) runs **daily** (`withoutOverlapping()`) and deletes the lines, the reports on them, the mutes and (from 0.21) the read markers of every room past its retention after it closed: event shoutbox and competition rooms 30 days, match rooms 90 days (`describe()->retentionDays` of the room's subject; a kind nobody registers keeps 90). Every room of an event — shoutbox, competition, match — closes when the event concludes or is cancelled. The
room row stays as a tombstone, so the desk URL still opens onto an empty,
closed room rather than a 404. No participant URL names a room, so for
participants nothing changes at the sweep: the wall was already gone. The
sweep runs across every brand and is not gated on `community`: switching
the module off does not stop a closed wall's clock. It is safe to run by hand at any time (`php artisan community:sweep-rooms`
in the scheduler or web pod); a room already swept has nothing left to
delete. If the scheduler role was down for days, the next run catches up —
there is no window it can miss.

A room closes on `EventConcluded` or `EventCancelled` whether or not
`community` is still on for the brand (#428): a brand that switches the
module off before its event ends still sees the rooms close, and the sweep
deletes their contents on schedule. A room whose event ended *before* it was
first opened (a competition or match room created after the event) is born
closed; that is intended, so a tournament desk that opens a chat after the
event ended finds it read-only. To close the rooms of an event that ended
while this fix was not yet deployed, set the clock by hand from the event's
own instant (`event:replay-details --with-state` is **not** the repair: it
re-emits only the event's *current* lifecycle event, which for an archived
event is `EventArchived`):

```
kubectl -n konventix exec deploy/konventix-web -- php artisan tinker --execute '$e = Konventix\Event\Models\Event::withoutBrandScope()->findOrFail("EVENT_ULID"); echo Konventix\Community\Models\Room::withoutBrandScope()->where("event_id", $e->id)->whereNull("closed_at")->update(["closed_at" => $e->concluded_at ?? $e->cancelled_at]);'
```

It prints the number of rooms it closed (one per room of the event: shoutbox, competition and match rooms), touches a room only while
its `closed_at` is empty, and leaves it empty for an event that has neither
concluded nor been cancelled. The next daily sweep deletes each room's
contents once its kind's days (30 or 90) have passed since that instant — at once, if they
already have.

**A dropped push channel polls instead of freezing (#340).** The wall
(`useRoomWall.ts`, formerly `useShoutboxWall.ts`) marks its channel down — and starts asking for new
lines every 15 seconds while the tab stays visible — on a
`pusher:subscription_error`, on ten seconds with no `subscribed` at all, or
outright when the page carries no Reverb key; it reverts and stops polling
the moment `subscribed` fires, the first time or on a reconnect. The real
#340 root cause was `resources/js/lib/reverbKey.ts` reading the Reverb key
from `#app[data-page]`, which Inertia v3 no longer populates — the payload
moved to `<script data-page>` — so the page ran keyless until that read was
fixed; after 0.10.1 a visible "Live-Updates sind pausiert" line on dev means
the push really is down, not that the key never arrived. The reader sees a
muted line under the wall the whole time it is down
("Live-Updates sind pausiert; neue Nachrichten erscheinen alle paar
Sekunden."). On the server, a broadcast that fails leaves both a
`community_shoutbox_broadcasts_total{outcome="failed"}` count and a
`Shoutbox broadcast failed` warning (`room_id`, `brand_id`, `failure` —
the exception class) in the web pod's log, so an outage shows up without a
metric query.

**Live state and who is here (0.21.0, #352).** A lock, unlock, close or
reopen of any room reaches open clients as `room.locked|unlocked|closed|reopened`
on the room channel (`Rooms\AnnounceRoomStateChanges`, an observer on `Room`,
so every path that saves the model pushes — the desk's lock, the event
concluding, a match finishing or being scheduled again); a mute or its lift
reaches the muted person as `room.mute.changed` on their own user channel.
All of it goes out through `BroadcastToRoom`, so a Reverb outage shows in
`community_shoutbox_broadcasts_total{outcome="failed"}` and the
`Shoutbox broadcast failed` warning exactly like a failed line. The presence
heartbeat (`POST …/presence`, every 60 s per open page and the hub card) is
throttled to 6 a minute per account (`community-presence`): a 429 on it is the
throttle absorbing tab flips, not an outage: the client keeps its list and backs
off for 30 s (the tab flips and reconnects that would add beats wait; the 60 s
interval carries on). Its
answer also carries the room's lock and the viewer's mute, so a push the
socket dropped is healed within a beat. A **404 on the heartbeat** means the
account may no longer read that room (withdrawn entrant, roster change,
access ended); the page closes the room, and the person drops off the list
within one beat. The lists live in Redis only, under
`community:{brand}:room:{room}:active` and `…:hub` (one sorted set each,
entries older than 150 s are not listed) and `community:{brand}:connection:{account}`;
nothing about presence is on disk, and a Reverb or Redis restart empties them,
correctly. To see who the server thinks is in a room:
`redis-cli ZRANGE community:BRAND:room:ROOM:active 0 -1 WITHSCORES`.

**GDPR.** Community's handler exports the subject's own lines (removed ones
too), the reports they filed, the mutes held against them and their
admission badges. Erasure deletes their lines outright together with the
reports on them, anonymises the reports they filed (reporter and note
nulled, the report kept), nulls their ULID wherever they acted as a
moderator on somebody else's row (who removed a line, locked a room, placed
a mute, resolved a report), and deletes their mutes and badges. Online and
away are never on disk, so there is nothing to erase for them.

**A socket that ignores `leave: true`.** When a heartbeat is refused with
404 and `leave: true` (the person lost access: admission ended, a roster
changed, the room closed for them), Konventix's own client unsubscribes from the
room channel at once. Reverb authorises a private channel only when it is
subscribed and never again, so a modified client that ignores `leave: true`
keeps receiving the room's live lines until its socket drops (a reload, a
deploy, the idle timeout). It receives nothing new through the HTTP endpoints,
which refuse it. There is deliberately no server-side kick (#428): the lines
are what the person could read a moment before, and the next reconnect is
authorised afresh. If a room must be silenced at once, lock it (the desk) or
restart Reverb.

**What to watch** (Platform dashboard, row "Shoutbox").
`konventix_community_messages_posted_total{brand}` counts lines accepted.
`konventix_community_shoutbox_broadcasts_total{brand,kind,outcome}` counts the
live push of a line or a removal to the room, `sent` or `failed`, by the
room's kind (`event`, `competition`, `match`; `unknown` for a room that
vanished). A
removal made at the desk is pushed with the room brand's Reverb
credentials, not the admin host's (which has none). A failed push never
fails the post or the removal — the change is already saved — but an open
wall does not see it until it is reloaded. A failed push does not make a
client reconnect, so the catch-up a reconnect runs only helps when the
outage also dropped that client's socket. Until then a removed line stays
visible on every open wall. This counter and
`KonventixShoutboxBroadcastFailing` are the only places a Reverb outage on
the wall shows. The matching exception is reported, so the Logs dashboard
has its message.

## The brand's Reverb credentials

Realtime — the waiting room's ticks, the notification bell, the shoutbox —
runs over one shared Reverb server with **one application per brand**
(ADR-0025). The brand's ULID is the application id, and the
`reverb_app_key` / `reverb_app_secret` columns on its row sign
subscriptions. A client holding one brand's key cannot subscribe to
another brand's channels: the isolation is by credential, not by channel
name and not by process. `BrandBroadcasting::useBrand()` applies a new
brand's credentials by swapping the Pusher client on the existing
`reverb` broadcaster (`PusherBroadcaster::setPusher()`), not by purging
the driver, so the channels `routes/channels.php` registered on it survive
every brand switch (#346).

**Nothing has to be provisioned.** The brand model mints a key and a secret
when the row is created, and `konventix:install` fills them in for a brand
that predates the columns. `REVERB_APP_KEY` in the deployment's ConfigMap
is empty **on purpose** and must stay that way: with
`REVERB_APP_PROVIDER=brands` the applications come from the rows, and the
variable is shipped present-and-empty only because `routes/channels.php`
builds a Pusher client at boot with string-typed parameters, so an absent
variable is a fatal `TypeError` on every artisan command. Setting it would
not help a brand; it belongs to the `config` provider, which this
deployment does not use (#224).

**What a missing key looks like.** The brand's pages log
`You must pass your app key when you instantiate Pusher` in the browser
console and no realtime feature works, while everything else on the page is
fine. `HandleInertiaRequests` passes the current brand's key to the page as
`reverb.key`, so an empty column reaches the browser as an empty key.
Confirm with a websocket handshake against
`https://<brand-host>/ws/app/<key>`: a healthy application answers
`pusher:connection_established`.

**Rotating one brand's credentials** is a deliberate act for a leaked
secret, not a schedule. There is no rotate command today: write new random
40-character values into the brand's two columns, and every currently
connected client of that brand drops and reconnects with the key its next
page load carries. Do it when the brand is quiet, and never in the middle
of a sale — the waiting room's ticks are what tell a queued buyer their
turn has come. A command that does this with a warning and a confirmation
is worth having before the first production rotation; it does not exist
yet.

## The operator console's Reverb application

The admin host resolves no brand (ADR-0029), so the console has its own
application on the shared Reverb server beside the brand ones (#374,
ADR-0025 amendment). Today it carries one thing: the Competition Board's
live ping on `private-competition-board.{eventId}`.

**Nothing has to be provisioned.** Its `app_id`, `key` and `secret` are
derived from `APP_KEY` — HMAC-SHA256 over the labels
`konventix.reverb.operator.id`, `.key` and `.secret`
(`Konventix\Platform\Realtime\OperatorReverbApp`) — so the web, queue and
reverb roles of one deployment compute the same values from the secret
they already share. Its only allowed origins are the operators' admin
hosts (normalised to the bare host Reverb compares against).
`REVERB_OPERATOR_APP_ID`, `REVERB_OPERATOR_APP_KEY` and
`REVERB_OPERATOR_APP_SECRET` pin a part by hand and win when set; with an
empty `APP_KEY` there is no operator application at all unless all three
are set. Rotating `APP_KEY` rotates this application with it: open
consoles fall back to the poll until they are reloaded. `php artisan
config:cache` writes the derived connection, secret included, into the
cached config file — the same exposure as `app.key` in that file, and
nothing more.

**How it is wired.** The console's pages carry the operator key as
`reverb.key` and `/admin/broadcasting/auth` as `reverb.authEndpoint`;
that route runs in the admin route group, so the signed-in user's console
scope is resolved before `BoardChannel::join()` decides. The board channel
is registered on the `reverb-operator` connection only, so a brand host's
`/broadcasting/auth` refuses it. Broadcasts go out on that connection,
never through the brand-swapped `reverb` one. `RefreshBoard` records every
board input change in `BoardPingCoalescer`, which queues one
`CompetitionBoardChanged` per event after the request (or queue job) that
changed the board — on the default queue, through Horizon like every other
job. Without `BROADCAST_CONNECTION=reverb` as the default broadcaster the
ping goes to the default broadcaster and never reaches a console; with
Reverb as default but without an operator application (no `APP_KEY`, no
overrides) no ping is sent. The board polls
every 60 seconds regardless.

**After a deploy, restart the reverb role.** It loads the provider class
at start and then resolves applications per connection; a process that
predates this release rejects the operator application id, and every
console stays on the poll. Releases restart the roles anyway; after a hand
rollout or on dev, restart it explicitly.

**"Live" stays off on the board.** The header reads "Refreshing every
minute" and the board still refreshes, just slower. Check, in this order:

1. The deployment broadcasts through Reverb with the brands provider:
   `BROADCAST_CONNECTION=reverb` and `REVERB_APP_PROVIDER=brands`. The
   `config` provider knows no operator application; with any other
   broadcaster the ping goes to that broadcaster and never reaches a
   socket.
2. The browser console shows no Echo or websocket errors, and the network
   tab shows `POST /admin/broadcasting/auth` answering 200. A 403 is the
   channel's own refusal — no `ViewCompetitions`, the event's brand
   outside the user's console scope, or `competition` off for that
   brand — and the poll carries the board by design.
3. `/ws` is routed to Reverb on the admin host too, not only on brand
   hosts. A websocket handshake against
   `https://<admin-host>/ws/app/<operator key>` answers
   `pusher:connection_established` when the application and the origin
   are right. Print the key with
   `kubectl -n konventix exec deploy/konventix-web -- php artisan tinker --execute 'echo Konventix\Platform\Realtime\OperatorReverbApp::fromConfig(config())?->key;'`.
4. The reverb role runs the current release (see above).
5. `APP_KEY` is the same value on the web, queue and reverb roles. A role
   with another key derives another application: the page signs with one
   secret and Reverb, or the worker, knows a different one.

**When pings are lost.** A ping that cannot reach Reverb fails its queue
job: one failed `Illuminate\Broadcasting\BroadcastEvent` per coalesced
ping among Horizon's failed jobs, the exception in the Logs dashboard. The
default supervisor runs it with `tries` 1, so there is no retry, and the
write that caused it has already succeeded — the next poll shows it.
There is no metric or alert of its own for this (#374, D-RVB-07; a
follow-up under ADR-0059 is in the Competition TODO): a Reverb outage
shows through `KonventixRoleUnavailable` for the reverb role and, while a
shoutbox is busy, `KonventixShoutboxBroadcastFailing`. Nothing needs
replaying.

**Known gap.** Nothing enforces that a future console channel registers on
`reverb-operator` and broadcasts on that connection; the first one after
the board has to do both by hand (Competition TODO).

## Mail quota

The default mail transport sits behind a mailbox provider that refuses
mail past a fixed number of recipients per hour and per day — netcup's
webhosting allows 100 an hour and 500 a day (forum.netcup.de, read
2026-09-21) — and a burst used to hit that wall on the transport and fail.
Since the 2026-09-21 bugfix round Messaging counts what it sends per
budget and window (`Mail\MailQuota`, `config/messaging.php`,
`MAIL_QUOTA_PER_HOUR` / `MAIL_QUOTA_PER_DAY`) and holds a non-urgent mail
that would cross either limit: the delivery log shows it `held` with
`hold_reason = mail_quota` and a `hold_until` at the start of the next
free window — the next UTC clock hour, or the budget's next midnight —
and the every-minute `messaging:flush-held` sweep releases it, checking
the quota again as it does so an exhausted window re-holds instead of
bursting. Nothing is dropped; in-app and push rows are not mail and never
wait; a console resend and an announcement's test mail are never held but
still count. An announcement's fan-out is a *bulk* send and waits for the
window even when the announcement is urgent (#354): every bulk mail is
written `held` under `mail_quota`, due at once, and the next
`messaging:flush-held` run releases it as far as the bulk share allows.
The pacing has to happen there, not when the mail is accepted: the counter
only moves once a worker has handed a mail to the transport, so the
hundreds of sends a wave accepts within seconds would all read the same
empty counter, while the sweep counts what it has released in its own run.
A wave therefore starts at most a minute after publishing. Identity's address verification, password reset
and registration-attempt notice go out urgent and are therefore never held,
so a person locked out during an announcement wave does not wait for the
next window (#355).

Budgets follow the account the provider is counting: a brand with its own
SMTP transport has its own hourly and daily count, keyed by its brand id;
every brand on the application's default mailer shares one (`default`).
Per-brand overrides live on the console's mail-settings page ("Sending
quota"; blank keeps the configured default) and the index shows the
effective pair per brand. The sale dashboard's Messages row shows the
share of each window already used and the mails held per hour;
`KonventixMailQuotaExhausted` fires when a window is full.

**Bulk share.** A bulk send may use only `MAIL_QUOTA_BULK_SHARE` of each
hourly and daily window (default `0.7`, clamped to 0.1–1.0; an application
environment variable — `extraEnv` in the chart — not a brand setting). On
the default budget a wave therefore gets 70 mails an hour and 350 a day;
the other 30 and 150 stay free for order confirmations, password resets
and the like. The limits compare against everything the budget has sent
in the window, not only the wave. The drain estimate on an announcement
counts with the share. A send that must go faster than a shared mailbox
budget allows needs no code: give the brand its own transport at a
provider built for volume (ADR-0028; the console's mail-settings page —
for example SES, Postmark, or Brevo/SendGrid over SMTP) and a matching
quota override on the same page.

**An announcement wave.** Publishing an announcement mails every active
member of its brand once by default (Identity's `BrandAudience`), whatever the
entry's visibility; every row the wave writes carries `correlation_key =
entry:<id>`, and a member who already holds a row under that key is
skipped, so a retry, a replayed event or unpublish → publish mails nobody
twice. The editor's "Notify" picker narrows the wave to the event's
confirmed registrants or its ticket holders (still only active members of
the brand). A wave for such an audience that reaches nobody — a mistyped
or foreign event ID, or an event nobody is confirmed for or holds a
ticket of — logs `Announcement audience is empty; nobody notified.` with
the `event_id`. The editor refuses an event-based audience without an
event; should an event arrive without one anyway, the wave falls back to
all members as a defensive net and logs `Announcement audience needs an
event; notifying all members instead.`
Only a *mail* row counts as done: a wave killed between a member's
in-app row and their mail row still mails them on the retry (and shows
the in-app notice twice). A placeholder address (`@pending.invalid`) gets a `skipped` row with
`status_reason = undeliverable_address`; a member missing from Messaging's
recipient read model gets no row and one warning per chunk
(`Announcement member has no recipient projection; skipped.`) —
`php artisan identity:replay-profiles` fills the gap. The editor's "Mail"
card shows the wave's mail rows by status and an "About done at" time;
"Open in message log" opens the log filtered to `correlation=entry:<id>`.
The test send on the same card writes `entry:<id>:test` rows, which the
card does not count; it is limited to ten sends a minute and thirty
addresses an hour per operator (the test mail is not paced by the quota,
so the address cap is what keeps it from eating the budget). The
estimate knows the quota, the bulk share and a pending digest window — a
normal announcement's mail first waits the topic's 30-minute window, or
until 08:00 in quiet hours — and nothing else: a stopped worker, a paused
queue or a provider refusing mail makes it wrong.

The wave is one job on the `messaging` queue. A wave that throws part-way
retries by itself after 30 s, then after 120 s, then every 120 s until
its 30 minutes are up. A wave that runs past the
messaging supervisor's 75 s timeout is picked up again after about 90 s
(`REDIS_QUEUE_RETRY_AFTER`); the wave's lock (`announcement-wave:<id>`)
expires after 90 s, so the redelivered job is not locked out. Either way
it resumes where it stopped, because nobody already mailed is mailed
again, and a wave that needs more than 75 s per attempt reaches everyone
over several attempts within 30 minutes. Only after those 30 minutes does
a stuck wave land in Horizon's failed jobs; a manual retry there is safe
for the same reason. A second publish of the same entry while a wave runs
waits behind it and sends nothing new; if it waits longer than 30 minutes
it fails without mailing anyone. If the messaging supervisor's timeout or
`retry_after` ever changes, the lock's 90 s expiry
(`SendAnnouncementNotifications::middleware()`) has to change with it.

A budget's day is a day in the budget's own timezone, and since 2026-09-21
(Round 4, D-MSG-10) that is the brand's mail-settings timezone only for a
brand with its own transport. The shared `default` budget rolls over at
**UTC midnight** whatever timezone the brands on it have set: the provider
counts the one mailbox account's day once, and keying it per brand let two
brands in different zones spend overlapping days against the same 500 —
and let a hold taken by one of them reopen at a midnight the counter
behind it had never reached. Setting a brand's timezone still moves its
quiet hours and its own day; it moves the daily mail budget only once the
brand has its own SMTP transport.

## Bounce collection

Since 0.33.0 (#562, ADR-0084) Konventix reads returned mail from a bounce
mailbox and suppresses dead addresses itself. It is **off** until a mailbox
is configured: without one, mail goes out exactly as before except for the
Message-ID, which is now Konventix's own (`<token@from-domain>`). Dev and
staging send through Mailpit, which returns nothing and has no IMAP — there,
verify with `messaging:ingest-bounce` (below).

**Setting up a mailbox** (the operator default first). Steps 1–6 work
anywhere; steps 7 and 8 need mail that leaves through a real SMTP relay and
a real IMAP mailbox — production after the Mailcow switch, or an instance
pointed at such a relay. On a Mailpit instance (dev, staging) nothing
leaves and nothing comes back, so neither step can be observed there:
verify the pipeline with "One bounce by hand" below instead.

1. Create a mailbox used for nothing else, e.g. `bounces@<domain>`, IMAP
   over TLS reachable from the cluster. Konventix processes every mail in it.
   The IMAP server must offer MOVE or UIDPLUS (Dovecot, hence Mailcow, does);
   Konventix never expunges folder-wide, so a server with neither is refused
   (reason `move`).
2. With VERP (the default), make the mail server deliver plus addresses
   (`bounces+anything@`) into that mailbox: Postfix
   `recipient_delimiter = +`; Microsoft 365 "plus addressing" on. **Mailcow:**
   recipient delimiter `+` is on by default; set the mailbox's "Tagged mail
   handling" to "Do nothing" (or "In subject") — the default "In subfolder"
   puts every `+token` mail into its own subfolder, which Konventix never
   reads (the folder stays empty, nothing is ever collected and no alert
   fires). Without plus addressing switch VERP off: attribution then relies
   on the signed Message-ID quoted in the bounce.
3. Allow the SMTP login to use the bounce address and its `+` variants as
   envelope sender (Postfix `smtpd_sender_login_maps`, the Mailcow sender
   ACL, Microsoft 365 send-as).
4. DNS: the bounce domain's SPF must include the sending server. DMARC
   alignment through SPF holds only when the bounce domain is the From
   domain or a subdomain of it; otherwise the server must DKIM-sign with the
   From domain (the console warns).
5. Set an expiry on the mail server: Konventix never deletes, it moves each
   mail to `Processed` or `Unrecognised`, and both hold returned headers
   with personal data. Recommended: 30 days for `Processed`, 90 for
   `Unrecognised`.
6. Store the password in OpenBao at the `mail` group's path as
   `MAIL_BOUNCE_IMAP_PASSWORD` and set `mail.bounces.*` in the fleet values —
   or enter everything in the console (Mail settings > "Bounce-Postfach des
   Betreibers"). The environment's password is used only while the effective
   IMAP host and username equal the environment's own `MAIL_BOUNCE_IMAP_HOST`
   and `MAIL_BOUNCE_IMAP_USERNAME`: overriding either in the console without
   entering a password leaves the mailbox incomplete rather than sending the
   OpenBao password to another server. With egress policies on, add the IMAP
   host to `networkPolicy.egress.to` and port 993 (or 143 for STARTTLS).
7. Real relay and mailbox only: console "Verbindung testen", then
   "Testmail an mich senden" on a brand — the received mail's `Return-Path`
   shows `bounces+...@`.
8. Real relay and mailbox only: send one mail to a known-dead address (an
   instance with `MAIL_ALLOWLIST` needs it on the list); within five minutes
   the brand's "Letzte Bounces" lists it, the message log shows
   "Unzustellbar (Bounce)" and the Sperrliste the entry; lift it there and
   check that an account with that address loses its mark. Nothing arrives?
   Look into the mailbox's `Unrecognised` folder and check Mailcow's "Tagged
   mail handling" (step 2).

Brands with their own SMTP server get their own mailbox the same way
(Mail settings > the brand > "Bounce-Postfach"); a brand with its own SMTP
and no bounce mailbox sends as before. Switching a brand's own SMTP off
drops its bounce mailbox, password included. Mailbox passwords are never
flashed back into a form after a validation error.

**The collector.** `messaging:collect-bounces` runs every 5 minutes on one
scheduler (`onOneServer`), with a 4-minute budget and at most 200 mails per
pass. A mail whose recording keeps failing (a database error, say) stays in
the inbox and is retried each pass; after 3 days (by the server's internal
date, else the bounce's own `Date` header; a mail with neither at once) it
is moved to `Unrecognised` (failure reason `aged_out`, log line
`messaging.bounces.aged-out`) so it cannot starve the mails behind it. The
collector reads only mail not flagged `\Deleted`. With no mailbox configured
it still runs every 5 minutes and returns at once — that is expected, not a
fault.

**One bounce by hand.** `php artisan messaging:ingest-bounce <file.eml>`
runs one saved bounce through the same pipeline as the collector (classify,
attribute, record, suppress) and prints the outcome (`recorded (hard)`,
`duplicate`, `ignored`, `unrecognised`, `unattributed`, `malformed`,
`oversized`; oversized, unreadable and a failed recording — printed as
`effect failed (<exception class>)`, never the cause's message — exit
non-zero). On staging: send a mail to a test account, save a bounce for
it from any mail client as `.eml`, replace its references with the ones in
the sent mail's headers (`Return-Path`, `Message-ID`), `kubectl cp` it into
the pod and run the command.

**Roles.** `messaging.manage-suppression-list` (Sperrliste) is granted to
Operator Admin by the 0.33.0 migration; brand roles get it in the role
editor when a brand admin should lift suppressions.

**Watching the first runs.** The sale dashboard's "Messages" row (bounces
per hour, mail handled by outcome, minutes since the last clean pass) and
`messaging.bounces.collected` records under
`kubernetes.container_name:scheduler`. A steady stream of `unattributed`
means the relay rewrites the envelope sender or strips the `+` detail.

**Limits.** Relays that rewrite `MAIL FROM` for their own bounce handling
(SES, Mailgun, Brevo) never deliver bounces here. Mail sent before 0.33.0
carries no signed Message-ID, so its bounces are `unattributed`. Servers that
refuse top-level folders (an `INBOX.` namespace) fail with reason `folder`.
Complaint reports (ARF) land in `Unrecognised`. Alerts:
[KonventixHardBounceSpike](#konventixhardbouncespike),
[KonventixBounceCollectorStale](#konventixbouncecollectorstale).

## Waiting room caps

Each brand's waiting room hands one browser five new tickets an hour
(`WAITING_ROOM_CLIENT_CAP`, #133). The browser is recognised by the signed
`wr_client` cookie, which the waiting room sets on the redirect after a new
ticket. A returning ticket costs nothing: a visitor whose ticket cookie, or
whose signed-in account, still names a ticket the queue knows keeps it and is
charged nothing. The hour is a fixed window that starts with the first charge
against the counter, not a rolling one.

Cookie-less arrivals (a first visit, cleared cookies, curl, a crawler) and
each browser's first ticket of the hour are also charged to their network
address (an IPv6 visitor by the /64 their line is handed, so all the
addresses of one line count as one), with a ceiling of 200 new tickets an
hour (`WAITING_ROOM_IP_CAP`).
The second charge is what stops a stock of cookies minted ahead from
bypassing the ceiling: the cookie carries no issue time, so its age buys
nothing. That ceiling is what a LAN party behind one NAT address shares:
each person spends one slot of it per hour, and the rest of their hour's
tickets are charged to their browser alone. Size it at about twice the
attendees behind the NAT (phones and PCs, private windows). Every browser
hour is opened by a network charge, so the largest number of new tickets one
network can take in an hour is 200 × 5 = 1,000. The counters are keyed with
an HMAC on `APP_KEY`, so a counter key in a Redis dump or a log does not
give the address away. Rotating `APP_KEY` starts the hourly network counters
over, like a deploy of 0.35.5 does once.

**Sale-day tuning.** Set either value in the HelmOp's `extraEnv` (a
name/value list the chart merges into every role), wait for the Fleet poll,
and the changed pod spec rolls the pods, which read the new value on start.
Zero or a non-numeric value means "the default", not "off".

**What the address is.** With `TRUSTED_PROXIES` set to the pod CIDR (chart
value `app.trustedProxies`, required since chart 0.10.5), the address is the
visitor's own, taken from the ingress's `X-Forwarded-For`. A sender outside
that list is counted by its real connection address, whatever
`X-Forwarded-For` it claims. A trusted proxy list is not enough on its own:
if anything in front of the ingress source-NATs (a cloud load balancer
without proxy protocol, a kube-proxy `externalTrafficPolicy: Cluster`
service), every visitor arrives from the same few addresses and the whole
audience shares one ceiling of 200. Check it before a sale: the ingress
access log, or a logged `$request->ip()`, shows real client addresses, and
during a smoke test through the public host the "refused by cap" panel's
`ip` line stays flat.

**What to watch.** The sale dashboard's "Tickets refused per minute by cap"
(`waiting_room_tickets_refused_total`) and the `Waiting room refused a new
ticket.` warnings, whose `cap` is `client` or `ip`. Neither carries an
address or a client id. A steady `ip` line during a sale means a network is
bigger than the ceiling: raise `WAITING_ROOM_IP_CAP`. A refused visitor sees
a 429 page naming the wait and whether the browser or the network ran out,
and `Retry-After` says when that counter's window resets.

## Webhook throttle

The three PSP webhook endpoints take 120 calls a minute per provider per
source address (`COMMERCE_WEBHOOK_RATE_LIMIT`, `WebhookThrottle`, #178). A
call past that answers 429 with `Retry-After` and never reaches its handler.
The providers retry a 429 on their own schedule (Stripe with exponential
backoff over up to three days, Mollie on a fixed schedule), so a throttled
webhook is delayed, not lost. The per-source budget relies on the ingress
preserving the client address (`TRUSTED_PROXIES`, #258); an ingress that
SNATs would make every caller share one budget per provider. Each refusal is
the `throttled` outcome on the sale dashboard's "Webhooks per minute by
provider and outcome" panel and a `PSP webhook throttled.` warning. Set the
limit through `extraEnv` as above; zero or a non-numeric value falls back to
120. The alert and what to do about it: [KonventixWebhookThrottled](#konventixwebhookthrottled).

## Support requests

Since Round 4 (#88, #304, ADR-0063) a visitor can say that something is
wrong from any page, and the operator console can too. The report is a
`support_requests` row: what the person typed, one or more of the five
categories (*purchase affected*, *not visible*, *does not work*, *looks
wrong*, *suggestion*), and the technical context they could not be expected
to quote — **both correlation ids**, the route, the release, the brand, the
previous page and the last five visits, the viewport, and the last
JavaScript error the page produced. No IP address is stored anywhere, no
cookies, no form contents of the page being reported, no screenshot; the
dialog lists what goes along before it is sent.

The two correlation ids are the point of the whole feature. `pageCorrelationId`
belongs to the request that misbehaved and is what to paste into the Logs
dashboard; `submitCorrelationId` belongs to the POST that filed the report.
A report therefore arrives already carrying the key to its own log lines
(ADR-0056).

**Where a report lives.** `filed_on_brand_id` records which brand host it
came in on and is *provenance, not a scope*: the console inbox lists across
every brand, and a report filed on the operator console has no brand at all
— it appears under `console` on the dashboards and in the alert
annotations. `support.view-requests` sees the inbox,
`support.triage-requests` moves it, and `support.view-reporter-contact` is
needed to see an unmasked address; every unmasked view is in the audit
trail. `permissions:sync` materializes the **Support Desk** role for every
brand — Support is always on and cannot be switched off per brand
(ADR-0063).

**States.** `received` → `seen` (set automatically the first time somebody
opens it in the console) → `in_progress` → `resolved` or `wont_fix`, with a
reopen from either terminal state back to `in_progress`. Only a terminal
state sets `closed_at`, and `closed_at` is the only retention clock.

**Retention.** `support:purge-requests` runs daily at 03:20 and deletes
closed reports — with their threads — once
`support.retention.days` (`SUPPORT_RETENTION_DAYS`, 180 by default) has
passed since they closed. An **open** report is never purged however old it
is: its age is a triage problem, not a retention one, and
`KonventixSupportUnseen` is what reports it. A window of zero or less is
refused by the sweep rather than obeyed. Compliance's retention-rules UI is
deliberately not wired to this yet; the window is config.

**Privacy.** A subject request reaches Support's own GDPR handler, which
answers for an account **and** for a bare e-mail address — a guest report
is personal data about somebody who never had an account. Erasure nulls the
account id and the address, replaces what the person wrote (in the report
and in their own replies) with `[removed on request]`, and drops the user
agent, the viewport, the visit buffer and the captured client error. The
row itself stays: it is the operator's record that something was broken on
a given release, and what is left says nothing about who reported it.

### The escalation is a notification chain (#464, since 0.37.0)

New reports do not reach everybody at once; they climb a ladder of stages
until somebody reacts. Since 0.37.0 (#649, ADR-0095) the ladder is Messaging's
notification chain for the notice type **New support request**
(`support.request-opened`), edited at `/admin/notifications/chains` in the
operator console (**Messaging > Notification chains**, operator admin only,
`messaging.manage-notice-chains`; run `permissions:sync`, the release job does).
The old page `/admin/support/escalation` redirects there with Support's type
picked, and `support:escalate` is gone: Messaging's `messaging:advance-notices`
fires the due stages every minute. See
[Notification chains and on-call (0.37.0)](#notification-chains-and-on-call-0370)
for how chains work.

Nothing has to be configured again. The 0.37.0 migration copied the operator's
groups, stages and roles and every request with a reached stage or a pending
clock into the chain tables, so a request that was climbing keeps climbing,
exactly once, and its "Benachrichtigt" card still shows the history. Where no
stages were configured the default chain applies (D-ESC-08): the operator
admins immediately, the filing brand's triage holders after four hours with
night pause (22:00 to 08:00 in the brand's timezone), and for a console filing
the operator admins only. The 0.36 tables `support_escalation_*` and
`support_request_escalations` stay until #654 for a rollback and are no
longer written.

A role or a group changes who is paged without editing the stages; a role
renamed on a brand stops matching until the stage is updated (the page says
so). Stage 1 can carry a delay of its own, counted from the opening, and its
own night pause; a stage-1 notice that is still pending when someone reacts is
dropped, like the later stages. Support's notices carry no acknowledge button:
its own reactions (seen, assigned, a reply, a state change) stop the ladder.
`KonventixScheduleStale` only fires when the whole scheduler is down; a
`messaging:advance-notices` that runs but fails, or a chain that reaches
nobody, raises no alert, so watch the panel "Escalations per hour by stage" (a
flat line while reports arrive is the sign), the scheduler log and the log line
`A notice reached nobody at this stage`.

Single-operator assumption: a console filing has no brand, so ticks and jobs
resolve its operator through the oldest-brand fallback. That is right for one
operator per install (ADR-0001, as in Messaging); several operators would
need an operator column on `support_requests`.

### Reporter access

A signed-in reporter follows their own report under **My support requests**
in the account menu; nothing to operate there, and no capability — the page
answers 404 for anything the signed-in account did not file. A guest follows
theirs through a **signed link valid 30 days**, mailed in the receipt. Both
see the report, the technical context and the **external** thread only; an
internal note never leaves the console, and a reporter's reply arrives as an
external message that notifies the request's assignee, or without one the
people the reached chain stages have notified (only those who can still
see the request; nobody while a delayed stage 1 is still pending).

Mails after the receipt are gated on `contact_consent` — the "you may
contact me" checkbox. Without it, state changes and replies are readable on
the page but are never sent. The console's reporter card prints which way
that went, so an operator knows before they write whether anybody will be
told.

**"My link does not work."** That is normal after 30 days and after a mail
client has wrapped the URL. The page a dead link lands on is not a 403: it
is a form with one field, the eight-character reference, and one button.
Pressing it mails a fresh 30-day link **to the address stored on the
report** — never to an address typed into the form, which is why there is no
address field and why nobody needs to be talked through one. Tell the person
to press the button; nothing has to be done in the console.

It answers the same sentence whether the reference exists, never existed, was
purged by the retention sweep, or belongs to an account rather than a guest.
So "they pressed it and got the confirmation" is **not** evidence that a mail
went out. If one really did not arrive, check `/admin/messages` for a
`support.request-link` send to that report's address, and the suppression
list for that address.

**The throttle** is three re-issues an hour, keyed on the **reference**, not
on the caller — the inbox is what is being protected. A fourth press inside
the hour answers 429 and the page says so. There is no override: the person
waits, or an operator reads the answer out of the console and replies in the
thread, which reaches them on the same address without a link at all. The
limiter is `support-link`, declared in `SupportServiceProvider`; the report
form's own limiter, `support-report`, is a different budget.

Nothing else revokes a link inside its 30 days, and a link grants read and
reply on **one** report. Once the retention sweep has purged a report, its
link answers 404 and a re-issue sends nothing.

## Notification chains and on-call (0.37.0)

Since 0.37.0 (#649, ADR-0095, D-NTF) Messaging owns *who is told, in which
order and after how long* when the application raises an operational notice.
Support's new-report escalation (#464) and all Commerce operator notices run
through it; metric alerting (vmalert, Alertmanager) stays separate and keeps
its own rules (D-NTF-12).

**A notice type** is a kind of operational notice a module registers at boot,
the way it registers a mail topic: a key (`support.request-opened`,
`commerce.payment-failed`, `commerce.stock-exhausted` and so on), a label, a
default chain, a default delivery mode and a rule for who may see the subject.
The page lists exactly the types the modules registered. Commerce has eleven:
the ten former operations-notice kinds (`stock-exhausted`, `payment-failed`,
`payment-reconciled`, `payment-reversed`, `dispute-opened`, `payment-unapplied`,
`unit-refund-failed`, `sweep-cancelled-unsettled`, `legacy-payment-reversal`,
`deferred-order-placed`) plus `commerce.checkout-abandoned` (D-NTF-08). A
module raises a notice with a dedupe key per subject (for example
`payment-failed:{orderId}`), so the same problem is one notice however often it
is reported. Admission's holder change and `messaging.dunning-notice` are not
on chains yet.

**Default chains.** Until an operator saves a chain for a type, its default
applies; nothing has to be configured for the system to work.

| Type | Stage 1 | Stage 2 |
|---|---|---|
| `support.request-opened` (D-ESC-08) | operator admins (`platform.access-admin`), at once | the filing brand's `support.triage-requests` holders after 240 min, night pause; none for a console filing |
| every `commerce.*` type (D-NTF-06) | operator admins, at once | the brand's `commerce.manage-products` holders after 240 min, night pause |

The night pause is 22:00 to 08:00 in the brand's timezone (Messaging's brand
setting); a stage whose time falls in the night fires at 08:00.

**Delivery modes** (D-NTF-05), chosen per type on the chains page:
*Chain* (stage 1 at once or after its delay, further stages while nobody
reacts), *Daily summary* (recorded and reported once a day, see below),
*In-app only* (stage 1's people get an inbox entry at once; no mail, no push,
no further stage) and *Off* (nothing is recorded or sent). `commerce.checkout-abandoned`
defaults to *Daily summary*, every other type to *Chain*.

**Acknowledging** (D-NTF-04). A notice without a case of its own is answered by
acknowledging it: the **Acknowledge** button in the in-app inbox, or the signed
link in the mail (valid 7 days, for the account it was sent to). The first
acknowledgement stops the remaining stages and shows the other recipients
"Acknowledged by X at HH:MM"; a second one changes nothing. Whoever may see the
subject may acknowledge. Support's notices have no button: its own reactions
stop the ladder.

**The 08:00 summary** (D-NTF-07). For a type in *Daily summary* mode the notice
is only recorded. `messaging:send-notice-summaries` runs hourly and, once the
brand's clock has passed 08:00, sends one message per brand and type to the
people of stage 1 of that type's chain; with nothing to report nothing is sent.
A run that missed 08:00 sends at the next hour; an entry recorded after 08:00
waits for the next morning.

**The commands.** Both are scheduled in `MessagingServiceProvider` and
dispatched as the system actor.

| Command | Schedule | What it does |
|---|---|---|
| `messaging:advance-notices` | every minute, `withoutOverlapping` | fires every stage whose clock is due: resolves the targets, applies the recipient guard (a member who cannot see the subject is skipped and recorded), sends, writes the stage run and the audit event |
| `messaging:send-notice-summaries` | hourly, `withoutOverlapping` | the 08:00 summary described above |

Neither takes options. Both are safe to run by hand; stages and entries are
claimed under row locks and are never sent twice.

**Setting up chains and the roster after the release.** Do this on every
instance once 0.37.0 runs:

1. Run `permissions:sync` if the release job has not (it grants
   `messaging.manage-notice-chains` to every role that held
   `support.manage-escalation`; operator admins only, never a brand role).
2. Open `/admin/notifications/chains` (**Messaging > Notification chains**).
   Support's chain was carried over from 0.36; check it.
3. Create the **notice groups** you want to reuse (for example "Sale day
   team") and, for each Commerce type that matters, set the stages. A sensible
   production start for the payment types: stage 1 the on-call roster, at
   once; stage 2 the group or the role "Brand Admin" after 30 minutes; stage 3
   after 240 minutes with night pause. Without this, real payment problems
   reach only the operator admins until the 240-minute stage.
4. Open `/admin/notifications/on-call` (**Messaging > On call**), enter the
   weekly pattern, add exceptions for swaps, holidays and event weekends, and
   read the *Gaps* card for the next 7 days.
5. Put the stage targets "Whoever is on call" into the chains that should page
   the roster.
6. File one test support report from a brand host and check the mails and the
   "Benachrichtigt" card, then trigger one Commerce notice on staging (a real
   failed payment, see the first check below).

**The roster** (D-NTF-10) is one plan per operator, without areas: a weekly
pattern (weekday, start, end, people; a slot that ends at or before its start
runs past midnight) plus exceptions (a swap, a holiday; an exception without a
person is an explicit gap, at most 366 days). An exception replaces the
pattern in its range. The roster is resolved when a stage fires, so a change
applies to the next stage, not to stages already sent.

**The on-call gap** (D-NTF-11). If nobody is on call when a stage with the
roster target fires, the stage counts as reached with nobody notified, the
timeline records "Nobody was on call; the next stage followed at once", and
the next stage is due immediately. The chains page warns about a stage that
notifies nobody at all, the roster page about gaps in the next 7 days, and the
log has `A notice reached nobody at this stage`. A chain that ends in a gap
reaches nobody: always end a chain on a stage that has people.

**The timezone rule.** A notice's wall clock (the night pause, the 08:00
summary) is the *brand's* timezone; a notice without a brand uses the
application zone. The roster has one clock per operator: the timezone most of
the operator's brands share (the oldest brand's wins a tie, the application
zone without brands); the roster page prints it next to the grid. The scheduler
itself, and so every `dailyAt`, runs on the application timezone.

**Rolling back.** The previous image works: the migrations are additive and the
Support tables stay until #654. Notices raised since 0.37.0 are then simply
no longer advanced.

## Abandoned checkouts (0.37.0)

Since 0.37.0 (#649, ADR-0094, D-CHK) a buyer who opens a checkout and walks
away no longer produces an order that was "cancelled", urgent mails to every
admin and mails to themselves.

**The status.** The checkout-grace sweep (`commerce:expire-carts`; the legacy
direct-order sweep `commerce:expire-registration-orders` keeps `cancelled`)
ends a pending cart order as
`abandoned` (label "Checkout abandoned") instead of `cancelled` when there is
no invoice and no credit note, no payment a person booked or waits to book, no
money (succeeded, reversed or unapplied), and every hosted attempt ended with
an abandon reason (Stripe `checkout_expired`, Mollie `expired`/`canceled`,
Unzer `canceled`, or `superseded` when the buyer started a new session) or
there was none. A real failure (Stripe `async_payment_failed`, Mollie `failed`)
stays `cancelled` and still pages the chain. An abandon raises
`PaymentAttemptAbandoned`, never `PaymentFailed`, and counts in its own metric.

**No mails.** No buyer mail for an abandon (`commerce.payment-failed`,
`registration.cancelled` for `cart_expired`/`cart_line_removed` on a registration
that was never paid), no `registration.submitted` before an instant payment, no
`commerce.order-confirmation` for a hosted PSP, and no staff notice per
abandon. A real failure mails the buyer at most once per order. Staff get the
`commerce.checkout-abandoned` daily summary at 08:00 (count, total, buyers with
at least two abandoned checkouts or three payment attempts and no purchase
since, a link to the filter), and none on a day without abandons.

**The lists.** Commerce > Orders hides abandoned checkouts by default; the
toolbar filter **Orders > Abandoned checkouts** (`?view=abandoned`) shows them.
"My orders" hides them behind a link. The registration list hides the never-paid
registrations a cart ended, and its filter **Checkout > Abandoned checkouts**
(`?checkout=abandoned`) shows them. Statistics do not count either as cancelled.

**Retention and the purge jobs** (D-CHK-06). Thirty days after the checkout was
abandoned, two daily jobs delete it. Thirty days lie past the 7-day window in
which the payment reconciliation still asks the provider about a pending
attempt, so late money finds its order first.

| Command | Schedule | Deletes |
|---|---|---|
| `commerce:purge-abandoned-checkouts` | daily 03:17 | the order, its lines and discount rows, payment attempts, the cart and its lines; each deletion audited as `commerce.order.abandoned-checkout-purged` |
| `registration:purge-abandoned` | daily 03:40 | the never-paid registrations a cart ended (`cart_expired`/`cart_line_removed`), 30 days after `cancelled_at`, then announces `RegistrationPurged` so Admission, Commerce, Competition, Resources and Community drop their projection rows |

Neither takes options. Exclusions: nothing is deleted if money arrived (even
unapplied), an invoice or credit note exists, a coupon use is not plainly
given back, or (registrations) the registration was ever confirmed or invoiced.
Both re-check these under lock, so a late payment saves the row.

**Rollout step, once per instance.** After the 0.37.0 migrations, move the
orders the old sweep cancelled:

```sh
php artisan commerce:reclassify-abandoned-orders --dry-run   # lists them, changes nothing
php artisan commerce:reclassify-abandoned-orders             # moves them to abandoned
```

The dry run prints a table (order id, reference, brand, total, placed at) and
"Dry run: N order(s) would move to abandoned". It is idempotent: a second real
run moves nothing. On production exactly four orders are expected (references
`VGZMSEGS`, `9R1RC1KP`, `F92AZ4B3`, `SCKQBH5G`); anything else is a reason to
stop and look. The command is audited and runs as the system actor.

**Verification queries** (read-only, run against a replica or in a read-only
transaction; no application command writes through them).

```sql
-- Operator notices by kind and recipient count
select payload->>'kind' kind, channel, count(*) n, count(distinct recipient_id) recipients,
       min(created_at), max(created_at)
from messaging_messages where template_key = 'commerce.operations-notice'
group by 1, 2 order by 1, 2;

-- Reported orders with their payment attempts
with n as (
  select distinct substring(payload->>'url' from '/orders/([0-9a-z]{26})') order_id
  from messaging_messages where template_key = 'commerce.operations-notice' and channel = 'mail'
)
select right(o.id, 8) ref, o.status, o.total_gross, o.created_at, p.status, p.failure_reason,
       p.created_at, p.failed_at
from n join orders o on o.id = n.order_id left join payments p on p.order_id = o.id
order by o.created_at, p.created_at;

-- Buyer mails about an abandon
select template_key, payload->>'cancelReason' reason, count(*), count(distinct recipient_id)
from messaging_messages
where template_key in ('registration.cancelled', 'commerce.payment-failed')
group by 1, 2;

-- Order status mix (after 0.37.0: abandoned instead of cancelled)
select status, count(*) from orders where legacy_source is null group by 1;
```

Expected a week after the rollout: no new `commerce.operations-notice` rows
caused by abandons, and no new `registration.cancelled` or
`commerce.payment-failed` rows with reason `cart_expired`, `cart_line_removed`
or an abandon reason. To follow the clocks, count open chain notices:
`select notice_type, stage_reached, count(*) from messaging_notices where acknowledged_at is null and next_stage_at is not null group by 1, 2;`

## GameOps

Game servers from Spawnpoint, matches through TMT2 (`app-modules/game-ops`,
design `docs/superpowers/specs/2026-10-05-gameops-design.md`, ADR-0012 as
amended by D-GOP-05…17). The module is gateable: a brand with `game-ops`
off runs its tournaments by hand exactly as before, and none of GameOps'
listeners do anything for it.

### Setting a brand up

1. Switch `game-ops` on for the brand (console: Brands → the brand →
   Modules). `competition` must be on too — every trigger comes from it.
2. Give the desk the role `GameOps Operator` (or a role with
   `game-ops.view-sessions` and `game-ops.operate-sessions`); the
   catalogue needs `game-ops.manage-catalogue` and the server catalogue
   `game-ops.manage-servers` (both are in the role). The connections page needs
   `game-ops.manage-connections`, which is operator-only: only an
   operator-scope role holds it, never a brand role. Changing a
   connection's base URL or token URL clears the stored password, webhook
   secret or TMT2 token unless you type it in again in the same save.
3. **Connections** (`/admin/game-ops/connections`):
   - **Spawnpoint**: the base URL is Spawnpoint's internal ingress (TLS,
     reachable from 10.0.0.0/8 only, `/v1/...` routed, contract
     `api-v0.2.2`): production `https://spawnpoint-api.example.org`,
     development `https://spawnpoint-api-dev.example.org`. Then the
     Authentik token URL (`https://idp.example.org/application/o/token/`),
     client id, service account and app password (OpenBAO
     `kv/workloads/konventix/spawnpoint`), and — only on the one
     instance Spawnpoint posts to — the webhook HMAC
     (`kv/workloads/spawnpoint/webhook`, field `hmac`).
   - **TMT2**: the base URL — production runs in namespace `tmt2`
     (`http://tmt2.tmt2.svc.cluster.local:8080` in-cluster,
     `https://tmt.example.org` on the internal ingress), development in
     `tmt2-dev` (`http://tmt2.tmt2-dev.svc.cluster.local:8080`,
     `https://tmt-dev.example.org`); the game servers themselves run in
     `cs2` / `cs2-dev`. Then Konventix' **own TMT2 admin token** — the
     operator creates it in TMT2 (`storage/access_tokens.json`) and keeps it
     in OpenBAO (`kv/workloads/konventix/tmt2`, dev
     `.../konventix/tmt2-dev`, field `token`); it is entered here, per brand.
     Also the URL TMT2 can reach this instance on (the public brand host, or
     the web Service on port 8000).
   - Press **Test connection** on both cards.
4. **Games** (`/admin/game-ops/games`): a game with engine `cs2` and a mode
   per match type, each with its Spawnpoint template (picked from the live
   list), TTL and lead minutes.
5. **Game servers** (`/admin/game-ops/servers`, optional): the hand-run
   servers the desk can pick when Spawnpoint cannot deliver — a name, the
   game (or any game), address, port, the TV port if the server has one,
   the RCON password and the join password if it has one. The passwords
   are stored encrypted and never shown again: a blank field keeps the
   stored one, a changed address or port clears a blank one (type it in
   again), and a checkbox removes one. A server cannot be deleted while a
   match holds it; disabling it only stops the desk being offered it.
6. In Competition, pick the game, the mode and the map pool on every
   video-game discipline that should run automatically.

### The webhook URL to give Spawnpoint

Spawnpoint posts every lease event to one URL:
`<host>/api/game-ops/webhooks/spawnpoint`, where `<host>` is either a public
brand host of the receiving instance (`https://sxlan.de`) or its in-cluster
Service (`http://<release>-web.<namespace>.svc.cluster.local:8000`). The
route answers on any host. Only one instance can be the target; every other
instance (staging, a second dev) leaves the webhook HMAC empty and learns
lease phases from the one-minute `game-ops:reconcile` (and the five-minute
`game-ops:resync`) — at most a minute slower, otherwise the same. With the chart's
NetworkPolicy on and in-cluster delivery, list the namespaces the webhooks
come **from** in `networkPolicy.extraIngress`: Spawnpoint's own release
namespace (`spawnpoint`, dev `spawnpoint-dev`) and TMT2's (`tmt2`, dev
`tmt2-dev`). The game servers' namespaces (`cs2`, `cs2-dev`) send nothing
to Konventix. The two in-cluster URLs, with `<release>` and `<namespace>`
of this Konventix install:

- Spawnpoint: `http://<release>-web.<namespace>.svc.cluster.local:8000/api/game-ops/webhooks/spawnpoint`
- TMT2 (the connection's "Konventix URL for TMT2" is the part before
  `/api`): `http://<release>-web.<namespace>.svc.cluster.local:8000/api/game-ops/webhooks/tmt2/<session>`

(Namespaces as of the Spawnpoint guide of 2026-10-05, which moved Spawnpoint
and TMT2 out of `cs2`.)

### The chat bridge

On a CS2 match with a live GameOps session, the game's all-chat appears in
the match room (controller icon) and what the rosters and the desk write in
the match room is said in the server as `[Web] <handle>: <text>` or
`[Orga] <handle>: <text>` (0.21.0 spec A4). Team chat, console lines,
TMT2/plugin commands (`.ready`, `!gg`) and empty lines are dropped on the
way in. On the way out a line is reduced to letters, digits, spaces and
`.,!?:()+-_/'#@&%*=<>[]`, cut to 120 characters, and limited to one line
every two seconds and 20 a minute per match (`GAME_OPS_CHAT_RELAY_PER_2S`,
`GAME_OPS_CHAT_RELAY_PER_MINUTE`); the excess stays on the web and is
counted `throttled`. A line TMT2 refuses is retried once after three
seconds and then dropped (`failed`). A match without a GameOps session, or
a session without a TMT2 match (not configured yet, configure failed), has no
bridge; a manual server is configured through TMT2 and is bridged like any
other. Dashboard: Platform → GameOps → "Chat lines per
minute" and "Chat relay p95". No line text, SteamID or rcon command is ever
logged. What Telescope (dev and staging only) guarantees: it does not record
the two chat events; the queued jobs' chat report and relay line are masked
there (session and message ids stay); and a query on the player-account
lookup or an insert into `community_messages` is recorded without its SQL
text and bindings (table name and duration only). The chat jobs
(`HandleHandlerWebhook`, `RelayChatLine`) are queued encrypted, so what the
Redis recorder, Horizon and `failed_jobs` hold is ciphertext. A failed chat
job therefore keeps an encrypted payload in `failed_jobs`; the scheduler
prunes that table daily with `queue:prune-failed --hours=336`, so a failed
job (chat or not) is kept for 14 days. Not covered: a log or database
snapshot you take yourself, and the match room's own `community_messages`
rows, which hold the line by design.

The names sent to TMT2 are filtered on our side as well, because TMT2 turns a
team name into `mp_teamname` rcon commands: team names keep only letters,
digits, space and `-_.` (NFKC first, at most 32 characters, "Team 1"/"Team 2"
when nothing is left), map names `A-Za-z0-9_.-/`, and SteamIDs must be digits.

### When Spawnpoint cannot deliver: manual servers

A session that could not get a server lands on the desk ("Needs the desk",
reason *No server could be leased*). On its page, **Attach manual server**
offers two ways. **From catalogue** lists the brand's enabled servers for
the match's game (and the any-game ones) from *Game servers*; a server
another match holds is greyed out with that match named, and one without an
RCON password stored cannot be picked. Picking one sends only its id: GameOps
copies the address, the ports and the passwords server-side, so the desk never
sees them. **Enter details** takes any reachable CS2 server's address, port
and RCON password (and the join password if it has one) by hand. Either way
GameOps releases whatever lease it still holds and sets the match up on that
server through TMT2. The passwords are stored encrypted on the deployment and
wiped when it is released; the catalogue entry keeps its own. If the server
turns out to be held after all (two desk members at once), the dialog says by
which match and nothing changes. A server is free again as soon as its match
is released, ended or failed.

**Release server** and **Abandon session** on a live match ask first and
are refused without that confirmation: after a match went live, its server
goes only on a desk decision. Releasing the server of a session that still
needed it (provisioning, configuring or live) also fails the session with
*The server was lost* ("Released by the desk."), and a live match is
stopped in TMT2; **Retry** or **Attach manual server** then brings it back.
On a session that has already failed, release only gives the server back.

### Cloned instances and one Spawnpoint

Never point two Konventix instances that share a cloned database at the same
Spawnpoint (a restored staging copy next to production, a second dev built
from a dump). `game-ops:resync` releases every lease labelled with the brand
that no open deployment of *its own* database owns, so each instance would
release the other's servers. Give the clone its own GameOps connection (or
none) before its scheduler runs; an instance label that makes the resync
ignore foreign leases is deferred (#424).

### A match nobody leased a server for

The lead tick leases no server for a session scheduled more than
`GAME_OPS_LEAD_FLOOR_MINUTES` (60) ago **and not announced since**, so
switching GameOps on again does not lease servers for matches that were due
hours ago. A late round is not stopped: Competition announces it when its
last side arrives, with the time the desk set before, and that announcement
counts as recent, so it gets a server on the next tick. Such a stale session
stays *Waiting* and its page says *Too late for automatic start*. If the match
is still to be played, press **Start server now**; otherwise abandon it.
Raising the floor (720 for SX31, D-GOP-35) keeps more of the past eligible:
abandon stale *Waiting* sessions first, or they all get servers on the next
tick.

## Merging two accounts

Console → Users → the account that should **survive** → "Merge accounts"
(`identity.manage-users`). Enter the other account's address and press
"Preview the merge": the console runs the whole merge as a dry run and rolls
it back, then lists what will move per module and every row both accounts
hold ("Held by both accounts") with how it is resolved. The merge button
unlocks only for the address you previewed; the same list is shown again
after the merge with what actually moved.

Before confirming, read the conflicts:

- **Registration for an event both accounts registered for** — both stay on
  the survivor. Cancel the one the person does not want, with them.
- **Open data-subject request** — stays on the closed account. Finish it
  there (Compliance → Requests) and tell the person.
- **Open cart on the same brand** — the closed account's cart is released by
  the next `commerce:expire-carts` run (every minute).
- **Shift role both accounts were assigned to** — the closed account's
  assignment shows as released in the roster. A crew admission that came
  with it moved to the survivor, who may now hold two for that event —
  check Admission and void the spare one.
- **API token issued by the closed account — still active, review** — the
  token keeps working on behalf of the closed (merged) account. Revoke it
  (Console → API tokens) and issue a new one as the survivor if it is still
  needed.

Protected uploads (competition proofs, gallery images, theme fonts) the
closed account made keep their original uploader
(`media_items.uploaded_by_user_id` is an actor column, like every approver
and moderator): an attached file stays reachable and attributed to the
closed account, it is not moved to the survivor. An upload of the closed
account that is not attached to anything yet can no longer be attached by
the survivor, because only its uploader may do that.

A merge and a preview both hold row locks on the two accounts and on the
person's rows in about 40 tables (and on every live game-ops match whose
roster lists the closed account) until they commit or roll back. Game-server
webhooks and desk actions on those rows wait meanwhile, so avoid running
either during live matches. After the commit the closed account is signed out
everywhere (its sessions are destroyed) and its remember-me token is cleared.

A merge cannot be undone. If one module fails, nothing is merged and the
console shows the error; the failure is in the application log with the
module's listener in the trace. The audit trail records
`identity.accounts.merged` with the counts per module (no ids of other
people).

## Releasing a version

A release is a tag on `main`; the tag pipeline consists of one job,
`release:image`, which renames the commit's already-published `sha-…`
image to the version (since #345 it no longer rebuilds or retests the
commit). So: merge into `main`, wait until main's `publish:image` job is
green, then push the annotated tag. A tag pushed on a commit whose image
main has not published yet fails `release:image` with a message that
says so; wait for main and retry the job — nothing is half-released. The
security scanners (`gitlab-advanced-sast`, `gemnasium-dependency_scanning`)
run automatically on every `main` push and advisory; `semgrep-sast` stays
a manual job because it must never run beside advanced SAST on one ref.
The chart follows: sync the observability copy if dashboards or alert
rules changed, bump `Chart.yaml`, merge, tag; dev pulls any `0.x` chart
within five minutes, and after every rollout run the post-rollout
backfills listed under **Backfilling the ticket's read models**.
The release carrying #163 needs one extra step: `permissions:sync` narrows
Brand Admin to brand-grantable capabilities; move orga accounts from
Operator Admin to brand roles afterwards.

## Emergency hotfix (no tests, image only)

The normal release path is a develop pipeline of 25 to 30 minutes, then a
release merge request into `main` whose pipeline runs the suite again before
the image is published and tagged. For a real emergency (a critical PHP or
dependency CVE, a production break during an event) there is a shorter lane:
a branch named `hotfix/<slug>` whose push pipeline **builds and publishes the
image and does nothing else**: no tests, no image smoke test, no scans
(`build:image:hotfix`, `publish:image:hotfix`). That is a decision to ship
unproven code. It needs the operator's go for the specific fix, and nobody
starts one on their own.

### When it is allowed

The operator says "hotfix" for this fix, and at least one of: production is
broken for users (a failing purchase, admission or sign-in path, 5xx above the
alert threshold), a CVE is exploitable in what runs in production and the fix
is a small dependency or code change, or an event is running and the fix cannot
wait for the regular release. Anything else goes through develop. If the
fix is large (more than a handful of files), or needs a migration, say so
before starting: the image-only path proves nothing about either.

### The flow

1. **Cut the branch from the production tag**, not from develop: develop holds
   unreleased work. Find the tag production runs (the chart's `appVersion`
   in the instance's pin, for example `v0.45.5` on `main`):

    ```bash
    git fetch origin --tags
    git switch -c hotfix/<slug> v0.45.5
    ```

    Pick the **next free patch version** (`v0.45.6` if the tag does not exist,
    and no release branch or open release merge request has taken it). Versions
    live only in tags and in the chart (there is no version file in the app),
    so a hotfix number collides with nothing in the code.
2. **Make the smallest possible fix** (one commit, ideally a cherry-pick of a
   fix that already exists on develop with `git cherry-pick -x`). Run the
   affected test file locally if you can; the pipeline will not. Push the
   branch. ~5 to 15 min of work, not counted below.
3. **The branch pipeline** builds the image and publishes
   `registry.example.org/konventix/konventix:sha-<short sha>` (about 10 to 15 min,
   the Docker build with develop's layer cache; the copy to the sha tag is
   seconds). Nothing in it can fail for a test reason, only for a build
   reason.
4. **Tag the branch head** `vX.Y.Z` (annotated, message `Release X.Y.Z`).
   The tag pipeline is `release:image` alone: it retags that sha image as
   `X.Y.Z` (under 2 min). No main pipeline is in between: that is the whole
   saving. It fails with a clear message if the branch pipeline has not
   published the sha image yet; wait and retry the job.
5. **Chart, then staging pin**, as for any patch: a konventix-helm release
   branch bumping `version` and `appVersion` to `X.Y.Z` (and re-syncing the
   observability copy from the tag), merged, tagged `vX.Y.Z`; then a
   fleet-workloads MR pinning the **staging** instance's chart to `X.Y.Z`
   (about 15 min together, most of it the chart tag pipeline and Fleet's
   reconcile). `run037/release-hotfix.sh <version> <branch>` does steps 4
   and 5 and waits for the staging rollout; `--dry-run` prints the steps.
6. **Look at staging by hand.** Nothing tested this image, so staging is the
   smoke test: `/up`, sign in, the broken path itself, the horizon pod running
   without restarts (`kubectl -n <ns> get pods`), the console version line
   showing the hotfix commit. About 5 min.
7. **Production pin only on the operator's go**, as a fleet-workloads MR for the
   production instance (same one-line `version:` pin as staging; rollback is
   the pin back, see **Rolling back a release**). The script never does this.
   Run the post-rollout steps of the fix, if it has any.

Estimated total from a pushed branch to staging serving the fix: about 30 to
35 minutes, against about 50 for the regular patch path.

### Bringing the fix back (the same day)

The hotfix branch has the production tag as its base, so it carries only the
fix on top of what `main` already is. Bring that *same commit* into both
long-lived branches, by merging the branch (not by re-typing or cherry-picking
the change), so that git sees one change and the next regular release neither
loses nor duplicates it:

- **`main`:** a merge request `hotfix/<slug>` into `main`, merged normally
  (this also puts the tag's commit on `main`'s history, so `git describe` and
  the chart's observability sync find it there). Its pipeline is an ordinary
  train pipeline with the whole suite, and it is the first real test the fix
  gets: ~30 min, after the fact. **Read it.** If it is red, the fix went to
  production broken: decide between a follow-up fix on the same branch
  (a new patch number, same flow) and rolling production back.
- **`develop`:** `git switch develop && git merge --no-ff hotfix/<slug>`,
  pushed the usual way. Resolve any conflict here, once. Use a merge, not a
  cherry-pick, because the later release merge request from develop into `main`
  would otherwise bring a second copy of the change and conflict with the
  first on any file both touched.

After both, the regular release proceeds as always from develop, and its
version is the next patch number **after** the hotfix's (a hotfix `0.45.6`
makes the next regular release `0.45.7`, even if `0.45.6` was planned for it:
renumber the release branch, the chart and the milestone; the tag `v0.45.6`
exists and is never reused). Delete the hotfix branch once both merges are
in. Leave a note on the issue (or open one) saying what shipped untested and
why.

### Rules

- The branch name decides the shape: only a push to `hotfix/*` runs the
  image-only pipeline. A merge request from a hotfix branch, and every other
  ref, runs exactly the pipelines it always did, and a version tag is
  `release:image` alone whoever pushed it.
- The Docker build still compiles the bundle and installs the dependencies, so
  a syntax error or a missing dependency fails the build; a logic error does
  not.
- The pipeline definition is read from the branch, so the hotfix lane exists
  only on a branch whose base contains it. That is true for every hotfix branch
  once the production tag was cut from a `develop` that holds the commit adding
  `build:image:hotfix` (the first regular release after it lands). Until then,
  cut the branch from the production tag and make `git cherry-pick -x` of that
  CI commit its first commit; git merges the identical change away when the
  branch goes into `main` and `develop`. Check with `git show <tag>:.gitlab-ci.yml
  | grep -c 'build:image:hotfix'` (1 or more means the tag has it).

## Backup and restore

The targets, the accepted risk and the restore order are ADR-0070; the
runbook with the commands is `docs/restore.md`. Two console commands
belong to that story: `commerce:invoice-retention` reports (never deletes)
archived invoices past their §147 AO retention window, and
`commerce:verify-invoice-documents` is the reconciliation step run after
any restore — it checks every `Invoice`/`CreditNote` with a `document_path`
against the `invoices` disk and flags a file no row references, exiting
non-zero on a missing document. A restore rehearsal is a quarterly operator
calendar item, the first one before the sale; `docs/restore.md`'s
"Rehearsals" table is where each one is recorded.

## Rolling back a release

A rollback is a Fleet pin change back to the previous chart version, never
`helm rollback` (Fleet reconciles it away). Migrations are forward-only
(ADR-0049 section 9): the older code runs on the newer schema. All commands
use `export KUBECONFIG=~/.kube/config` and `NS=<instance namespace>`.

1. **Decide.** Criteria: 5xx above the alert threshold after a rollout, a
   broken purchase or admission path, a failed migrate hook. The operator
   decides, the on-call person executes.
2. **Maintenance on (optional, for a user-visible break).** Cluster-wide,
   because the chart sets `APP_MAINTENANCE_DRIVER=cache` on the `persistent`
   store. Note the secret: `https://<host>/<secret>` bypasses the page.
   `/up` stays exempt so pods stay ready; PSP webhooks get 503 and the
   providers retry.

    ```bash
    S=$(openssl rand -hex 16); echo "Bypass: https://<host>/$S"
    kubectl -n $NS exec deploy/konventix-web -c web -- \
      php artisan down --render="errors::503" --retry=60 --secret="$S"
    ```

3. **Drain (only if the release changed queued job payloads).** Otherwise
   SIGTERM plus the 90 s grace is enough.

    ```bash
    kubectl -n $NS exec deploy/konventix-horizon -c horizon -- php artisan horizon:pause
    kubectl -n $NS exec deploy/konventix-horizon -c horizon -- php artisan horizon:status
    kubectl -n $NS scale deploy/konventix-scheduler --replicas=0
    ```

    Wait until the Horizon UI shows no running jobs. With the scheduler at
    0 replicas `KonventixScheduleStale` fires after 5 minutes; expect it, or
    silence it for the window.

4. **Pin back.** Open a fleet-workloads MR changing `version:` in
   `apps/<instance>-app/helmop.yaml` to the previous chart version, merge it
   with `glab mr merge --sha <full sha>`, bump `spec.forceSyncGeneration`,
   and wait until the previous chart shows `deployed`:

    ```bash
    helm -n $NS history konventix
    ```

    Never pin `image.tag` or a digest apart from the chart version. Chart
    0.26.0 with a 0.25.3 image runs `konventix:schedule-work`, which does
    not exist there, and the scheduler crash-loops. The opposite pair
    (chart 0.25.3, image 0.26.0) is harmless: the framework's
    `schedule:work` exists in the newer image.

5. **Migrations.** None are rolled back; the migrate hook runs again with
   the older image and finds nothing to do.
6. **Back up.** The pin-back's `helm upgrade` resets the scheduler to one
   replica itself, and Horizon's pause is per master supervisor, so the pods
   the rollback replaced come up unpaused; the two commands below are then
   no-ops and only matter when nothing was replaced. Leave maintenance,
   then check `APP_VERSION`, `/up`, a shop page, the console and the Errors
   dashboard.

    ```bash
    kubectl -n $NS exec deploy/konventix-horizon -c horizon -- php artisan horizon:continue
    kubectl -n $NS scale deploy/konventix-scheduler --replicas=1
    kubectl -n $NS exec deploy/konventix-web -c web -- php artisan up
    ```

7. **Last resort.** When the app cannot start at all, route the hosts at
   the reverse proxy to the static page from `maintenance-page-sxlan-de`
   (503 plus `Retry-After: 3600`).

### Rollback rehearsals

Each rehearsal runs 0.26.0 to 0.25.3 and back, first on dev, then on staging.

| Date | Instance | From → to | Duration | Findings |
| ---- | -------- | --------- | -------- | -------- |
| 2026-10-17 | dev (`konventix`) | 0.26.0 → 0.25.3 → 0.26.0 (fleet !100, !101) | rollback 2 min 43 s (maintenance on to `up`), round trip 4 min | None. The pre-rendered 503 page stayed up through the image swap (`/up` 200 throughout); the 0.25.3 chart ran the scheduler as `schedule:work`, 0.26.0 as `konventix:schedule-work`; no restarts; no drain needed (no job payload changes). |
| 2026-10-17 | staging (`konventix-stage`) | 0.26.0 → 0.25.3 → 0.26.0 (fleet !102, !103) | rollback 2 min 2 s, round trip 3 min | None; same observations as on dev. |

## Deployment freeze

From 2026-11-18 00:00 until 2026-11-22 24:00 (Europe/Berlin; SX31 runs
2026-11-20 to 2026-11-22) no planned releases go to prod. The freeze is
soft: hotfixes and urgent fixes still go to prod, each by the operator's
explicit go, preferably as a patch release on the current minor and with the
rollback path above at hand.

## Alerts

### KonventixMetricsDown

The scraper got no answer from `/metrics` for five minutes. Either every
web pod is down (KonventixRoleUnavailable fires too) or the secret the
scraper presents no longer matches `HEALTH_ENDPOINT_SECRET`. Check
`kubectl -n konventix get pods`, then the vmagent log for `konventix`:
404 means a wrong or missing secret — `VerifyHealthSecret` answers a
missing route on purpose rather than confirming the endpoint exists to a
caller who cannot open it (ADR-0029) — connection refused or a timeout
means the NetworkPolicy.

A 500 is the application failing to render. Until 0.24.0 one stored
series of the wrong shape did that: promphp writes a counter's label
names into its Redis hash once, when the counter is first seen, so a
release that adds a label (0.23.5's `kind` on
`community_shoutbox_broadcasts_total`) left two names next to
three-value samples and every scrape died on a `ValueError` from
`array_combine()`. Since 0.24.0 `App\Observability\RenderMetrics`
renders catalogued metrics under the catalogue's label names and leaves
samples of any other shape out, logging `metrics.samples_skipped`
(metric, labels, stored labels, count) once per pod. The old-shaped
samples are dead weight from then on; to drop them, delete that one
metric's hash on the metrics Valkey
(`valkey-cli --scan --pattern 'konventix:metrics:*<metric name>*'`, then
`DEL` the `counter:`/`gauge:`/`histogram:` key it lists) — the next write
recreates it with the current labels.

### KonventixHealthCheckCritical

One of Database, Redis, Horizon, Schedule or WaitingRoom has reported
failed or crashed for five minutes. Open `admin/health` on the admin host
for the check's message. Database and Redis: the backing service; Horizon:
the horizon deployment; Schedule: the scheduler deployment; WaitingRoom:
the waiting-room supervisor is not draining (KonventixWaitingRoomStuck
says the same from the metric side).

### KonventixHealthCheckFailed

A non-critical check (Cache, DebugMode, UsedDiskSpace) has failed for
fifteen minutes. DebugMode failed means `APP_DEBUG=true` on a
non-local instance: fix the ConfigMap now. UsedDiskSpace: the storage
volume; see which path `HEALTH_DISK_CHECK_PATH` names.

### KonventixQueueJobsFailing

A job exhausted its attempts in the last five minutes. The summary names
the class and queue. The Logs dashboard "Failed jobs by class" panel and
the `queue.job` record with `outcome=failed` carry the exception. Horizon
under `admin/horizon` lets you retry once the cause is fixed.

### KonventixQueueBacklog

The oldest pending job on a queue has waited over a minute for ten
minutes. Either workers are down (see Horizon processes per queue) or a
job is slow. `messaging` backlog during a sale is mail volume and can
wait; `waiting-room` backlog means visitors are not being admitted. The
`low` queue (invoice and credit-note PDFs) is excluded here and has its own
`KonventixLowQueueBacklog`.

### KonventixLowQueueBacklog

The oldest pending job on the `low` queue has waited over fifteen minutes
for fifteen minutes. `low` renders invoice and credit-note PDFs on a niced
supervisor (timeout 60 s, two processes in production): nothing waits for
them, so a backlog during a sale is expected and harmless, but one that
does not drain afterwards means the `low` supervisor is down or a render is
failing (see `KonventixQueueJobsFailing` and Horizon). Orders and payments
are not affected; only the PDF attachment is late.

### KonventixWaitingRoomStuck

Tickets are queued but no admission run happened for three minutes. The
`waiting-room` supervisor is not running its tick: check the horizon
deployment and `admin/horizon`; the scheduler must also be up, it
dispatches the batches. Visitors on the holding page see no progress
while this fires.

### KonventixWebhookSilence

A provider has sent no webhook at all since a payment that should have been
answered by now (critical, five minutes after the gauge goes above zero).
`konventix_payments_awaiting_webhook{provider}` counts payments that are
`pending` on a still-`pending` order, opened a hosted session (`external_id`
set), are older than `commerce.metrics.webhook_overdue_minutes` (45: the
31-minute Stripe session plus about 15 minutes for Stripe to deliver
`checkout.session.expired`) and were created **after** the provider's last
webhook arrival (the seed of the first scrape after deploy when none was ever
recorded). Even an expired or abandoned checkout makes Stripe send
`checkout.session.expired`, so a count that stays above zero means delivery is
broken, not that payers are slow.

A payment leaves the count again 75 minutes after it became overdue (120
minutes after it started, by default): one checkout grace (60 minutes) plus
one run of the 15-minute `commerce:expire-carts` sweep, which by then has
asked the provider and settled or cancelled the order. A payment still
pending after that is the sweep's case (see `unknown_payment_grace_hours`),
not a silent webhook, so one stale row can no longer hold this alert lit
until the provider next sends anything (#560).

The 45 minutes assume Stripe's 31-minute session. Mollie and Unzer hosted
payments can legitimately stay open longer, so an instance taking either
should raise `commerce.metrics.webhook_overdue_minutes`
(`COMMERCE_WEBHOOK_OVERDUE_MINUTES`) accordingly.

Before 0.30.0 the rule compared the last webhook's age against 15 minutes
while any order was pending, so in a quiet period the first new checkout
tripped it a minute later while the payer was still typing their card
(#535). Abandoned checkouts no longer fire it: a session now ends after 31
minutes and the gauge only looks at payments that outlived it.

Check the provider's dashboard for webhook delivery errors, the ingress log
for `api/commerce/webhooks/<provider>` with a non-2xx status, and that the
webhook URL and signing secret in the settlement console are current (a
refused Stripe delivery also raises KonventixStripeWebhookRejected).
`commerce:reconcile-payments --pending` settles what the provider knows about
meanwhile.

If the Orders list shows nothing pending for the brand the metric names,
compare `konventix_payments_pending` on `/metrics` with
`select brand_id, count(*) from orders where status = 'pending' group by 1`.
Before 0.6.2 the gauge only wrote rows for brands with a pending order, and a
row once written stayed in Redis at its last value after the order was
cancelled — dev carried `payments_pending{brand="sxlan"} 1` for two days
against an empty table (2026-09-13). Since 0.6.2 every brand is written on
every scrape, `0` included. A stale row from an older release goes away with
`valkey-cli --scan --pattern 'konventix:metrics:*payments_pending*' | xargs
valkey-cli del` on the app's Redis; the next scrape rewrites it.

### KonventixStripeWebhookRejected

A Stripe delivery failed verification and was answered with 400 (warning,
named by `reason`). Since #268 each refusal writes one
`Stripe webhook rejected; the delivery did not verify.` warning and
increments `stripe_webhook_rejected_total{reason}`. Read the reason:
`secret_missing` means no signing secret is configured (console or
environment), `signature_mismatch` a secret that does not match the
endpoint's (rotated or copied from another endpoint), `payload_invalid` a
body that is not a parseable event. The warning carries `ip`,
`payload_bytes` and, when the body decodes, `event_id` / `event_type`, never
the body or signature. While it lasts no Stripe payment settles, so
KonventixWebhookSilence follows once a payment outlives its session.

### KonventixWebhookThrottled

A provider's throttled webhook calls have kept appearing for five minutes (a
burst of a couple of minutes is enough): `payment_webhooks_total{outcome=
"throttled"}` kept rising. The limit
is per provider per source address, 120 a minute by default (#178); a refused
call answers 429 with `Retry-After` and never reaches its handler.

What to check: every refusal writes a `PSP webhook throttled.` warning that
carries `provider`, the source `ip` and `retry_after`. Compare the address
with the provider's published webhook egress ranges. A PSP address means a
replayed backlog or an unusually busy sale settling, so raise the limit. A
foreign address means a flood, and the limit is doing its job; a
NetworkPolicy or an ingress rule that drops that source answers it for good.

How to raise the limit: set `COMMERCE_WEBHOOK_RATE_LIMIT` through the chart's
`extraEnv` in the HelmOp; zero or a non-numeric value falls back to 120.

The alert is a warning, not critical: the providers retry a 429 on their
own schedule (Stripe with exponential backoff over up to three days, Mollie
on a fixed schedule), so a throttled webhook is delayed, not lost. If it
lasts, `KonventixWebhookSilence` is what escalates. The per-source budget
relies on the ingress preserving the client address (`TRUSTED_PROXIES`,
#258); an ingress that SNATs would make every caller share one budget per
provider.

### KonventixPaymentFailureRate

More than 30 percent of at least ten payments failed in ten minutes at
one provider. Look at the Sale dashboard "Payments per minute by provider
and outcome" and the provider's dashboard for a declined-reason pattern;
a card-network outage looks exactly like this. Nothing to fix in the
application unless the failures carry an application error.

### KonventixHttp5xxRate

Over five percent of at least twenty requests answered 5xx for five
minutes. The Platform dashboard "5xx per minute by route" names the
route; the Logs dashboard "Latest error records" has the exception with
its trace. A single broken route during a sale: consider disabling the
feature for the brand rather than rolling back.

### KonventixCheckoutSlow

Checkout p95 above three seconds for ten minutes. Compare with the
database (Pulse slow queries under `admin/pulse`), the payment provider's
API latency (webhook p95 on the Sale dashboard is a proxy), and CPU per
role. Scaling web replicas helps only if CPU is the limit.

### KonventixErrorsLogged

The application logged error or worse in the last five minutes. Open the
Logs dashboard "Latest error records". Known noise gets fixed at its
source, not filtered here; this alert is the generic "something is
wrong" and stays sensitive on purpose. A scheduled command's own records are
in VictoriaLogs under `kubernetes.container_name:scheduler` (its output goes
to the scheduler container's stderr, `/proc/1/fd/2`, #270).

### KonventixScheduleStale

`health:schedule-check-heartbeat` has not run for five minutes: the
scheduler pod is down or wedged. `kubectl -n konventix get pods -l
app.kubernetes.io/component=scheduler`; its log shows `schedule.task`
records (level info) when healthy. Without it: no waiting-room ticks, no cart expiry,
no health checks, no backups.

### KonventixResourceHoldSweepStale

`resources:expire-holds` has not finished a run for ten minutes. The
scheduler runs it every minute; it releases *clocked* holds (direct holds
with a `hold_expires_at`) with reason `expired`. Seat bookings a
registrant picked are confirmed in the same transaction as their hold and
are never touched by it (ADR-0060), so nothing a participant sees is lost
while this fires — but an expired direct hold keeps its resource until
someone tries to confirm it, and the place looks taken. The same goes for a
row ticket's checkout hold (ADR-0090): a row whose payment never came stays
blocked for other buyers until the sweep, or the cart's own end, gives it
back. If
KonventixScheduleStale fires too, the scheduler is the cause. Otherwise
the command itself is failing: its `schedule.task` records on the Logs
dashboard carry the exception, and
`kubectl -n konventix exec deploy/konventix-scheduler -- php artisan
resources:expire-holds` runs one sweep by hand. The series only exists
once the command has completed at least once on the instance, so an
instance whose brands never switched Resources on never trips this alert;
the sale dashboard's "Seconds since hold sweep" stat shows the same age.

### KonventixRowTicketWithoutRow

A row ticket (ADR-0090) is paid, or waits for a transfer or a door payment,
and holds no row — for five minutes. The checkout held a whole row on a
clock (`resources.row_hold_minutes`, 30 by default); the payment came after
the clock ran out, and by then every fitting empty row was taken, or the
quota could not take the seats of the one that was free (design §6.4, R1).
The registration stands — the money is booked or owed — and its row claim is
`unplaced` with `confirmed_at` set; the gauge
`resource_row_claims_without_row` counts exactly those, and the sale
dashboard's "Row tickets without a row" stat shows the same. Nothing retries
by itself. The organiser opens the event's seat assignment
(`admin/events/{event}/seating/unplaced`), where the case is listed first,
and either frees a fitting row and moves the row ticket into it, or cancels
and refunds the registration. Many at once during a rush point at the
checkout outliving the clock: raise `RESOURCES_ROW_HOLD_MINUTES` towards the
checkout grace (70 minutes removes most of it, at the cost of parking rows
longer).

### KonventixLabelStationStalled

A label station (#655) has labels waiting and is not printing them, for five
minutes. "Not printing" is one of two things, and the Label stations tab of
the Einlass page (`admin/events/{event}/entrance/label-stations`) names the
station and which one: the printer reports `stopped` (out of labels, a
jammed roll, the printer off or in error, the CUPS queue disabled), or the
station has not asked for work for three minutes (the Raspberry Pi is off,
lost its network, or the client crashed). The gauge
`admission_label_stations_stalled` counts such stations per brand and reason;
`admission_label_jobs_open` counts the labels waiting. Only active stations
with open jobs count, and open jobs expire after thirty minutes, so the alert
clears by itself once nobody needs the labels any more; a quiet station with
nothing to print never fires it. Fix the printer or the Pi at the door; the
waiting labels print as soon as it polls again, or an operator reprints them
from the ticket page or the attendee list at another station. A client older
than 0.38.1 does not report its printer, so for those stations only "not
seen" can fire.

Check in this order: the **Printer** column of the station named by the
warning; the paper and the status light at the printer; on the Pi
`systemctl status` of the client and its log (setup and client behaviour are in
the client's repository, `konventix/label-station`); then the network. A 401 in the
client's log means the token was revoked or expired: enrol the station again.
The setup is described under
[Label stations](#label-stations--badge-labels-at-the-entrance-0380-655-adr-0098).

### KonventixDatabaseBackupMissing

No CNPG backup completed in 26 hours. The rule reads the Barman Cloud
plugin's `barman_cloud_cloudnative_pg_io_last_available_backup_timestamp`
(the platform backs up through the plugin; CNPG's own
`cnpg_collector_last_available_backup_timestamp` stays 0 there).
`kubectl -n konventix get backups`
and the CNPG cluster's status show the last attempt and its error; the
object store credentials are the usual cause. WAL archiving may still be
fine (next alert) but point-in-time recovery needs a base backup.

### KonventixWalArchivingFailing

The last WAL archive attempt failed after the last success, for fifteen
minutes. Recovery point objective is degrading by the minute. Check the
CNPG cluster status and the object store; disk on the primary fills once
WAL cannot leave.

### KonventixPodsRestarting

A pod restarted more than three times in thirty minutes. `kubectl -n
konventix describe pod <pod>` shows OOMKilled or a failing probe;
`kubectl logs --previous` shows the last words. Memory limits per role
are in the chart values.

### KonventixMigrateJobFailed

The pre-install/pre-upgrade migrate hook (`job-migrate.yaml`, chart
requirement §2, ADR-0049 §3) ran `konventix:migrate` and failed: `helm
upgrade` stopped before the rollout of the new release, and every pod
still runs the previous release's image. The job's
`helm.sh/hook-delete-policy` is `before-hook-creation,hook-succeeded` — a
failed job is *not* deleted on failure, only when the next release's hook
is about to create a new one — which is why the alert survives on
`kube_job_failed{condition="true"}`, kube-state-metrics's own record of
whether the Job (not a single retried pod) failed, until then.

`kubectl -n konventix logs job/konventix-migrate` has the exception; a
migration that references a table or column the previous release does not
have, or a stale secret the migration needs, are the usual causes.
`kubectl -n konventix get job` shows the failed job and how many of
`backoffLimit`'s attempts it used. Fix the migration or the secret, then
re-run the upgrade: the job is idempotent — `konventix:migrate` records
what has applied and only re-runs what did not, so re-running the same
release is always safe.

### KonventixClaimInviteMailFailing

More claim-link invitations failed to send than were sent in the last
half hour (#292). The links exist — the buyer was told to copy them — so
nobody is locked out, but a manager whose invitations never arrive stops
trusting the feature. `SendMessage` refused: look for "Claim link mail
could not be sent." in the logs, which carries Messaging's reason — no
resolvable address (the link is bound, so this means a malformed one got
past validation), a brand with no mail identity, or the mail transport
itself, in which case `KonventixQueueJobsFailing` fires beside this.

### KonventixMailQuotaExhausted

A brand's mail sending quota for the hour or the day has been fully used
for five minutes (see "Mail quota" above): the count Messaging keeps of
mail the transport accepted has reached the limit, so every further
non-urgent mail is being held with `hold_reason = mail_quota` and will be
released when the window reopens — the next UTC hour, or the budget's
next midnight (UTC for the shared budget, the brand's own timezone for a
brand with its own transport; see "Mail quota" above). Nothing needs
rescuing: the delivery log
(`/admin/messages`, status *held*) lists what waits and until when, and
the sale dashboard's "Mail held for quota per hour" panel shows the
backlog forming. What to decide is whether the limit is right. For a
brand on the default mailer the budget is the provider's and shared with
every other brand on it; if it fires during a sale, raise
`MAIL_QUOTA_PER_HOUR` / `MAIL_QUOTA_PER_DAY` only once the provider has
raised its own limit, or move the brand onto its own SMTP transport with
its own budget (console, mail settings). For a brand with its own
transport, the override on its mail-settings row is the knob. An hourly
alert that resolves itself within the hour on a publishing day is the
system working; a daily one on a sale day means the confirmations of the
last hours are queued until midnight and is worth a decision before then.

### KonventixHardBounceSpike

More than 20 hard bounces for one brand in 15 minutes (#562). Each one has
already suppressed its address and, for an account, marked it undeliverable
— nothing pauses automatically. Decide whether they are real:

1. Console › Mail settings › the brand › "Letzte Bounces": is it one status
   code across many addresses? `5.1.1` / `5.1.10` from many different
   receiving domains after an import means the imported list held dead
   addresses — the system working. The same code from one receiving domain,
   or anything that is not "user unknown", points at our side: DNS, a
   missing DKIM key, a blocklisted IP, an SPF record that lost the relay.
2. If it is our side: fix the cause first (the mail server's log, the
   DMARC reports), wait for one or two collector passes (5–10 minutes) so
   the late bounces of the broken wave are in — each late hard DSN
   suppresses its address again — then lift the wrongly created
   suppressions on the Sperrliste (Console › Sperrliste, filter by brand,
   "Sperre aufheben"). A lift also clears the account mark, and soft bounces
   from before the lift no longer count towards a new suppression. The soft list (D14 of the design)
   already keeps 5.7.x policy refusals from suppressing, so a burst that
   still fires here names "address does not exist" codes.
3. Record what it was under this heading with the date.

### KonventixBounceCollectorStale

`messaging:collect-bounces` has not finished a clean pass of one bounce
mailbox (`mailbox` label: `operator` or a brand slug) for 30 minutes (#562).
Nothing is lost: unread bounces stay in the mailbox and are collected once
the cause is fixed, but until then no address is suppressed.

1. Why: the sale dashboard's "Messages" row, or
   `konventix_mail_bounce_collector_failures_total{mailbox="…"}` by `reason`
   — `connect` (DNS, firewall, egress policy: the IMAP host must be in
   `networkPolicy.egress.to`), `auth` (password changed or expired), `folder`
   (the folder does not exist, or the server refuses top-level `Processed`
   / `Unrecognised` — servers with an `INBOX.` namespace), `move`, `other`,
   `aged_out` (a mail whose recording kept failing was filed under
   `Unrecognised`; the pass itself is clean). A mailbox that has never
   finished a clean pass reads `0`, so this alert also fires for a mailbox
   misconfigured from its first day. The scheduler logs `messaging.bounces.mailbox-failed` with the same
   reason under `kubernetes.container_name:scheduler`.
2. Console › Mail settings › Operator (or the brand) › "Verbindung testen"
   checks server, port, encryption, credentials and folder without
   changing anything.
3. Run it by hand: `kubectl -n <ns> exec deploy/konventix-scheduler -- php
   artisan messaging:collect-bounces` prints one line per mailbox.
4. If KonventixScheduleStale fires too, the scheduler itself is down — fix
   that first.
5. Passes are clean but bounces never show up (or land as `unattributed`):
   look into the mailbox's `Unrecognised` folder and check the mail
   server's plus addressing — on Mailcow the mailbox's "Tagged mail
   handling" must be "Do nothing" or "In subject"; "In subfolder" hides every
   `+token` mail where Konventix never reads and raises no alert.

### KonventixConsentGateBlocking

More than five consent prompts were raised for a brand in fifteen minutes
and not one agreement was recorded (ADR-0066, D-CPL-17). Everybody is
being asked and nobody is agreeing, which almost never means everybody
changed their mind. The sale has stopped and nothing else notices: no 5xx,
no failed job, no queue backlog — the logs look healthy, which is exactly
why this rule exists.

**The checkout has had two steps since ADR-0066 (D-CPL-07)**, which is
worth knowing before reading any of this. `/pay/registration/{id}`,
`/pay/order/{id}` and `/cart` are step one: the order, the deadline and the
settlement accounts, and **no legal text at all**. The texts and the one
accept control live on `…/confirm`, resolved for the provider chosen in step
one, and a brand with a single offered account is redirected past step one
on both pay pages. So a report of "the checkout shows no terms" is the
expected state of step one, and the page to look at is the confirmation.
Going back to step one clears the recorded provider and the acceptance with
it, by design — a payer may not be held to a list they never saw.

Three causes, in the order they are worth checking. **An unpublished or
un-effective text**: the interstitial and the checkout slot render nothing
to agree to when the policy a gate asks for has no published version whose
`effective_at` has arrived, so the control is empty and the POST has
nothing to record. `/admin/policies` for the brand, and the settlement
console's gap notice (#222), say which slug is missing. **A redirect
loop**: a gate that sends somebody to `policies.required` where the same
gate applies again — `require-contract-consent` is applied by each owning
module to its own routes and must never reach `policies.*`, the login
routes, `/my/*` or Support's report channel (T-9, ADR-0063). Watch one
request in the access log (`http.request` records) and see whether the
redirect repeats. **A broken control**: check the browser console on the
page the dashboard's "Prompts per hour by surface" names as the surface —
a page that never renders the checkbox cannot be agreed to.

The panel beside it is "Grants against prompts per hour". The refusal rate
is derived from those two series and is not a counter: the interstitial's
"Not now" increments nothing, on purpose, so a high gap is this alert's
evidence and not a separate number to chase.

### KonventixLoginFailureBurst

More than a hundred failed password sign-ins in ten minutes, held for ten
minutes (`identity_login_failures_total`, #769). People mistype, but not this
often at once: it is a guessing run, usually spread over many IPs so that the
per-IP limits see nothing. Look at the **Sign-up and sign-in abuse** row of the
platform dashboard: "Failed sign-ins per hour by network" tells whether the run
comes through Tor (`tor`) or not, and "Held back by the account limit" whether
single addresses are being hammered. The account limit (20 failed attempts per
address and hour, all IPs, then wrong passwords are refused at once) makes
a run pointless; this alert is the notice that it is happening. Nothing needs to be done unless an
account is reported as taken over: then lock it in the console and check its
sessions. On a sale day with thousands of sign-ins at once a short burst of
honest typos can raise it; if it fires with no matching run in the access log
(`http.request` records on `login.store`), note it and raise the threshold in
`contrib/observability/alerts/konventix.rules.yaml`.

### KonventixEntryConditionRefusalsAtDoor

More than three entry-condition declarations were refused at the entrance
in ten minutes for one brand (ADR-0066, D-ADM-06). Two readings, and the
door staff can usually tell them apart in a minute: a reduced-fare type is
being abused — people bought a student ticket without a student ID — or
the door is misreading the hint and refusing people who did bring what was
asked for.

Look at the registrations index filtered on entry-condition state for that
brand: it lists which condition is being refused and what the ticket told
the holder to bring (`document_hint`, printed on the ticket PDF). If the
hint and what the door is asking for disagree, fix the hint on
`/admin/entry-conditions` — it reaches tickets rendered from that point on
and the admissions issued afterwards; admissions already issued keep the
list they were stamped with, so tell the door directly as well.

Nothing needs rescuing at the turnstile either way. A refusal records a
fact: it never revokes the admission and never reaches Commerce (T-8), so
nobody is turned away by the system and no money moves. Whether a refused
person is let in is the operator's decision at the door, and an operator
who wants a *blocking* check sets `approval: required` on the registration
type instead, which is decided before the event rather than at the
entrance.

### KonventixSupportPurchaseAffected

Somebody has just reported a problem in the **purchase affected** category
(D-SUP-06). This is not a rate and not a threshold: it fires on the first
one in ten minutes, because the category means a person is standing in
front of a checkout that is not working for them right now, and nothing
else on this dashboard can tell you that. A quiet day with one of these is
the system working as intended.

`{{ $labels.brand }}` names the brand host the report came in on, or
`console` for a report filed on the operator console.

What to do, in order. **Open the console inbox**
(`/admin/support-requests`, filtered on the category) and read the newest
report: the reference is its last eight characters, upper-cased, and it is
the word the reporter has as well. **Paste the page correlation id into the
Logs dashboard** — the report carries the id of the request that
misbehaved, not only of its own submission, so the log lines behind the
problem are one query away and need no guessing about timestamps. **Check
whether it is already known**: the platform dashboard's Support row, the
payment panels of the sale dashboard and `KonventixPaymentFailureRate` say
whether this is one person's browser or everybody's checkout. If it is
everybody's, mark the report as a known issue with a notice — the dialog
then shows that notice to the next person about to report the same thing,
which is both kinder and quieter.

If several of these arrive within minutes of each other, treat it as a
payment incident and not as support volume: the reports are the symptom,
and `KonventixWebhookSilence` / `KonventixPaymentFailureRate` are where the
cause usually shows.

### KonventixSupportUnseen

A support report has been sitting in `received` — nobody has opened it in
the console — for more than an hour. The gauge is the age of the *oldest*
unopened report and reads 0 when there is none, so the alert resolves the
moment somebody opens the oldest one.

This is a staffing signal, not a fault: nothing is broken, somebody is
simply not reading the inbox. On a sale day or during the event that is
worth fixing within minutes, because the reports arriving then are the ones
that say the door or the checkout is broken. Off-season an hour is
harmless and the alert can be acknowledged.

Opening a report sets `seen` automatically, which is what ends the clock —
there is no separate "acknowledge" control to forget. If the inbox looks
empty while this is firing, check the brand filter: the gauge counts every
brand *and* the console-filed reports, and the console ones appear under no
brand at all.

### KonventixShoutboxBroadcastFailing

More than a fifth of a brand's shoutbox broadcasts failed over ten
minutes, with at least five attempted (see **Shoutbox** above). Participants
can still post — every line is saved — but nobody sees anybody else's line
until they reload, so the wall has stopped being live. The cause is almost
always Reverb: check the reverb role is up (`KonventixRoleUnavailable` fires
beside this if it is not) and that the brand's application credentials are
in place (**The brand's Reverb credentials**). The reported exception in the
Logs dashboard names the failure; a `QueryException` instead of a
`BroadcastException` means the broadcast could not read the line it was
sending, which points at the database rather than Reverb. Nothing needs
replaying once Reverb is back: clients catch up over HTTP when their socket
reconnects.

### KonventixCompetitionDisputeWaiting

A brand has had at least one disputed tournament match that the desk has not
decided, in a running competition, for 30 minutes (competition design §8.4,
§13). The two sides reported different results, or one side disputed a
recorded result, and both teams are waiting. Competition keeps no list of who
is on the desk, so nobody was messaged about it: the desk's own screen and
this alert are the only places a dispute shows.

Open the competition's desk in the console
(`/admin/competitions/{id}/desk`). Open disputes are listed at the top, each
with both sides' claims. Resolving one needs `RecordResults` before a result
exists and `CorrectResults` after, and it always needs a note, which both
sides are shown. The gauge drops the moment the dispute is resolved, and the
alert clears with it.

The gauge counts disputes, not how old each one is. A desk that resolves
every dispute within ten minutes but always has a new one open will also
fire this after 30 minutes. That is still worth a look, because it means the
desk is busy all the time. The *Tournaments* row of the Platform dashboard
shows the open disputes per brand over time.

### KonventixCompetitionStagesStalled

A brand has had at least one competition-board block stalled for 45 minutes: open matches, no pause in force, and no result for one and a half times the current round's turnaround (competition board design §5.3, §9.5). Somebody is not playing — they are in another competition, at a programme item, asleep or gone.

Open the competition board in the console (`/admin/competitions/board`), find the block with the *Stalled* badge, open it and read the People tab: it names who is live or due elsewhere. The Call-to-play tab sends the sides a notice (at most one per round every 15 minutes). The gauge is refreshed by `competition:board-tick` every five minutes, so the alert clears within one tick of the next result. Once the event is over or has nothing left to play the tick stops writing, the reading expires after 15 minutes and the gauge answers zero for the brand, so the alert cannot outlive the event.

### KonventixGameOpsProvisioningFailing

GameOps gave up getting a server for at least one match of the brand in the
last 15 minutes: Spawnpoint answered `Failed` (no server within its
allocation deadline) three times in a row, or refused the request outright
(unknown template, missing scope). The match is on the desk with the reason
*No server could be leased*.

Open *Game sessions* in the console, filter *Needs the desk*. The session's
page shows each attempt and its note. A configuration refusal (unknown
template, `insufficient-scope`) names the problem: fix the mode's template
or the connection and press **Retry**. Repeated `Failed` leases mean the
cluster has no free CS2 server — check the Spawnpoint templates card on the
connections page (`readyServers`) and ask the Spawnpoint side; meanwhile
attach manual servers.

### KonventixGameOpsWebhookRejected

Webhooks were refused with 401 in the last ten minutes. For `spawnpoint`
the signature did not match any brand's webhook HMAC, or matched one whose
brand does not own the lease; for `tmt2` the per-session token was wrong.
Usually the HMAC on the connections page is not the one Spawnpoint signs
with (OpenBAO `kv/workloads/spawnpoint/webhook`) — re-enter it.
Nothing is lost while this lasts: `game-ops:reconcile` still reads every
lease phase every minute (and `game-ops:resync` every five). Rejections nobody can explain are forgeries;
the warning log line names the event id prefix, never the body.

### KonventixGameOpsSpawnpointSilent

The instance Spawnpoint posts to has had no Spawnpoint webhook for 30
minutes while matches are live **on Spawnpoint servers**. Matches on a
static catalogue server or one the desk attached by hand never produce a
Spawnpoint webhook, so they do not count (the `provisioner` label of
`konventix_game_ops_sessions` is `spawnpoint`, `static`, `manual`, or `none`
while no deployment holds a server). Webhooks come only when a lease changes
phase, so one long final with nothing else going on can fire this —
otherwise matches end and start often enough that half an hour of silence
means delivery broke (Spawnpoint's webhook URL, the NetworkPolicy, the
ingress). GameOps keeps working on the one-minute `game-ops:reconcile` and the
five-minute `game-ops:resync`; the alert is
about latency, not lost state. Check the Spawnpoint side's delivery log and
`kubectl --context rancher -n ingress-public logs` for the webhook path.

### KonventixGameOpsSessionsUnhealthy

A live match has not been heard from by TMT2 for 20 minutes (10 minutes to
flag it, 10 more for the alert). GameOps never tears a live match down on
its own (D-GOP-03); the desk decides. Ask the teams whether they are
playing: a long tactical pause is harmless. If TMT2 lost the match (it
restarted), the session moves to *TMT2 lost or stopped the match* after two
consecutive "unknown match" answers and **Retry** sets it up on a fresh
server. A match someone stopped in TMT2's own UI (`MATCH_STOP`) lands there
at once, with its server already released. A match TMT2 lists as
finished while the session is live lost its `MATCH_END` webhook: the
reconcile reads the result from TMT2 within a minute and records it like the
webhook would (D-GOP-34), so it never reaches this alert unless TMT2's answer
does not name the session's two teams. A match TMT2 lists as stopped lost its
`MATCH_STOP`: it counts as silence and raises this alert. Check the result in
TMT2 and record it on the match in the tournament desk; that ends the session
and gives the server back. A result TMT2 reports after the session has
failed is shown on the session page (*Result reported late*), never recorded:
enter it at the desk.

### KonventixGameOpsChatRelayFailing

More than half of the match-room lines GameOps tried to say in the game
servers failed over ten minutes, with at least five attempts (see **The
chat bridge**). Matches are unaffected — the relay never touches a session —
but players in the server no longer see the web side. Check the TMT2
connection's **Test connection** in the console and TMT2's own logs: a 401
means the brand's TMT2 token was rotated; a 5xx or no answer means TMT2 or
the game server's rcon is down. Nothing needs replaying: lost lines are
still in the match room.

### KonventixGameOpsSessionsOverdue

A match of the brand is more than ten minutes past its time (five minutes
of grace, `GAME_OPS_OVERDUE_GRACE_MINUTES`, then five for the alert) and its
session is still *Waiting*, *Provisioning* or *Configuring*
(`konventix_game_ops_sessions_overdue{state}`): the teams are waiting for a
server. The tournament desk shows *No server yet* on the match; the badge
opens the session. *Waiting*: the lead tick did not lease (GameOps switched
off for the brand, the scheduler is down, or the session is past the lead
floor, see **A match nobody leased a server for**) — press **Start server
now**, or on a catalogue server **Attach manual server**. *Provisioning*:
Spawnpoint has not handed out a server yet (no free one, see
KonventixGameOpsProvisioningFailing). *Configuring*: TMT2 has not accepted
the match; the session page's note says why. When nothing helps, play on any
server, enter the result by hand and **Abandon** the session. A waiting
session past the lead floor is not counted, so leftovers do not keep this
firing after an event.

### KonventixGameOpsTmt2Silent

Matches are live, but no TMT2 webhook was accepted for 15 minutes (and 5 more
for the alert): results, map ends and in-game chat are not reaching
Konventix (RUN-01). The matches keep running and the reconcile still reads a
finished match's result from TMT2 every minute (D-GOP-34), so results arrive
late rather than never; chat from the game does not arrive at all. Check the
TMT2 connection's `webhook_base_url` (it falls back to `APP_URL` when empty),
that TMT2 can reach it (the chart's `networkPolicy.extraIngress` for the TMT2
namespace), and `konventix_game_ops_webhooks_total{source="tmt2"}` by outcome:
`rejected` means the session tokens do not match (see
KonventixGameOpsWebhookRejected), nothing at all means delivery broke.

### KonventixGameOpsProviderUnreachable

More than half of GameOps' calls to one provider (`spawnpoint`, `authentik`
or `tmt2`) failed with no answer or a 5xx for five minutes, with at least
three failures (`konventix_game_ops_provider_calls_total{outcome}`).
Spawnpoint or Authentik down: no new servers, no renewals; a running match
is not ended by it — a lease counts as gone only on Spawnpoint's own "lease
not found" or two unconfirmed 404s in a row (C2). TMT2 down: no new matches
can be set up, running ones are not probed (no sign of life, so they turn
*Server not responding* after ten minutes). Check the provider's pods and
ingress, and the connection's **Test connection** in the console; attach
catalogue servers by hand while Spawnpoint is out.

### KonventixRoleUnavailable

A deployment has had unavailable replicas for ten minutes. `kubectl -n
konventix get deploy` and `describe` on the one named; an image pull
error, a crash loop, or a node without room. Web unavailable means
visitors see errors; pulse unavailable means only the dashboard is stale.
