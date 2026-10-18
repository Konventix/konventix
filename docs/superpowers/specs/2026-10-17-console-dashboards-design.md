# Console dashboards (operator and brand) — design

Date: 2026-10-17. Target: built up across 0.27.0 – 0.31.0, each module's cards in the step that converts the module to ADR-0015 (`2026-10-18-adr-0015-completion-design.md` §3); all on prod before SX31.

## Intent

The console start page (`admin.dashboard`) is nearly empty today: two count tiles for operator users and a diagnostics card. The event dashboard (#92) is the only place with real figures. These releases turn the start page into a dashboard for the orga:

- **on top, what needs attention now** (to act on), and
- **below, trends over a chosen period** (to understand), with charts.

Agreed with the operator on 2026-10-17:

| Question | Decision |
| --- | --- |
| Purpose | Both, layered: attention and readiness on top, trends below |
| Operator vs. brand | One dashboard of module cards. One brand selected → that brand. "All brands" (operator users) → totals plus a per-brand breakdown. Operator-only zone on top for operator users |
| Areas | Next event readiness, sales and revenue trends, attention queue, community and reach |
| Time frame | Period picker: 30 days, 90 days, 12 months, custom; next event's sales curve overlaid with the previous event by days-before-start |
| Charts | Extend the own SVG chart components; no chart library |
| Freshness | Attention and readiness live; trends cached for 5 minutes |
| Layout | Fixed order; cards a person may not use do not appear |
| During an event | Attention and readiness refresh every 60 s while one of the brand's events runs; pause in background tabs |
| Architecture | Module cards with their own data endpoints (approach A); platform supplies period, attention registry, cache, card frame, charts |
| Gating | Action-based (ADR-0015): every figure is read through an authorizing `Query`; visibility follows the query's capability |

Konventix runs one operator per instance; "All brands" means all brands of that operator.

## Page

`admin.dashboard` (`AdminDashboardController`, `SelectionClass::BrandBound`) renders `admin/Dashboard.vue`. It follows the console brand selection (`ConsoleScope`):

- one brand active → that brand's dashboard;
- "All brands" (operator users only) → every card shows the total and a breakdown by brand (stacked chart or small table).

Under the heading sits the **period picker**: `30d` (default), `90d`, `12m`, `custom` with `from`/`to`. The period lives in the query string (`?period=90d`, `?period=custom&from=2026-08-01&to=2026-10-17`) so a view can be shared. Buckets: per day up to 90 days, per week beyond. Day boundaries: the brand's time zone (`ResolveBrandTimezone`); for "All brands" the operator's zone (`OperatorDateTimeFormat`'s zone). A custom range is capped at 24 months; an invalid period falls back to `30d`.

### Zones (fixed order)

1. **Operator** (operator users only): mail quota per brand (messaging), open data-subject requests with deadline (compliance), and the system links of today's `DiagnosticsCard`.
2. **Needs attention** — one list of items contributed by modules (live).
3. **Next event** — the brand's next or running event (live). With "All brands": one row per brand.
4. **Trends** — period charts (cached).
5. **Community & reach** — period charts (cached).

An empty attention list shows "Alles erledigt". A zone with no visible card is not rendered.

## Figures

Every module reads only its own tables (ADR-0004). Money is never summed across currencies: more than one currency → one chart and total per currency.

### Needs attention (live; item = count, optional age of the oldest, link)

| Module | Item | Link |
| --- | --- | --- |
| support | open requests; age of the oldest unseen | support queue, filtered open |
| commerce | Vorkasse (deferred) orders past due; payments pending | orders, filtered |
| resources | seat claims without a place (per event) | event seating, unplaced tab |
| competition | open disputes; score entries unconfirmed | competition desk |
| compliance (operator zone) | open data-subject requests; nearest deadline | subject requests |

### Next event (live)

| Module | Figure |
| --- | --- |
| event | name, dates, days to start (or "läuft" while running) |
| registration | tickets sold vs. capacity per ticket type (progress list; quota-aware as in `RegistrationStatsController`) |
| resources | places booked / held / free / unplaced (segment bar) |
| admission | only while running: checked in now vs. holders (as `AdmissionStatsController::checkedIn`) |

"Next event" = the brand's published event with the earliest end that has not ended; a running event wins.

### Trends (period; cached 5 min)

| Module | Figure |
| --- | --- |
| commerce | paid revenue per bucket (by payment time) and refunds per bucket (credit notes) as two series; totals paid / open (deferred, unpaid) / refunded |
| registration | confirmed tickets per bucket; next event's sales curve vs. the previous event of the brand, x-axis = days before start |
| admission | turnout per event that ended in the period: checked in vs. ticket holders (bar per event) |

### Community & reach (period; cached 5 min)

| Module | Figure |
| --- | --- |
| identity | new brand members per bucket (`brand_memberships.first_seen_at`), total members |
| community | active members (posted, commented or reacted in the period), number of posts |
| messaging | mails sent per bucket; mail quota used this month |
| gallery | images uploaded in the period |

With "All brands" every series is stacked by brand and every total shows a per-brand breakdown.

## Architecture

### Platform

- **`DashboardPeriod`** (value object, built from the request): `start`, `end` (instants), `bucket` (`day`|`week`), `timezone`, `key()` (for caching). Every module buckets with it; one place validates and caps.
- **`AttentionRegistry`** with the contract **`AttentionProvider`** (`items(Actor $actor, array $brandIds): list<AttentionItem>`) and **`AttentionItem`** data (`key`, `label`, `count`, `oldestAt` nullable, `url`, `severity` `info`|`warning`). Providers are registered by modules in their service provider. Each provider declares the `Query` class it reads through; the platform skips providers whose query the actor may not run and wraps each call in a failure guard (a throwing provider drops its items and is reported, the list stays). The list is delivered as a deferred Inertia prop.
- **`DashboardCache`**: `remember(module, card, brandIds, period, ttl 300 s, closure)` on top of `BrandCache` (key includes the sorted brand ids and `period->key()`).
- **Card registration**: modules add cards to the slots `admin.dashboard.next-event`, `admin.dashboard.trends`, `admin.dashboard.community`, `admin.dashboard.operator` via `SlotRegistry`. A card registration names its data endpoint and its `Query` class; the controller passes only cards whose query the actor may run (no load-then-403).
- **`ActionDispatcher`**: if it has no capability check for queries yet, it gets `canQuery(string $query): bool` (capability of the query for the current actor), used by the registry and the card filter.
- **Frontend**: `DashboardCard.vue` (fetches its endpoint with the period, skeleton / error / empty / content; refresh every 60 s for live zones while an event of the brand runs, `document.visibilityState` pauses it), `PeriodPicker.vue`, `AttentionList.vue`.

### Charts (`resources/js/components/charts/`, SVG, theme tokens `--chart-1..5`)

- `LineChart`: multiple series (revenue + refunds; current vs. previous event), legend.
- new `BarChart`: grouped or stacked bars (per-brand breakdown, turnout per event).
- new `Sparkline`: small trend inside `StatCard`.
- new `ProgressList`: labelled progress bars (ticket types vs. capacity).
- Every chart: `role="img"` with a text summary, a disclosable data table, an empty state; no inline styles (CSP), SSR-safe.

### Modules

Each module owns, per card: an authorizing `Query` (capability + brand scope, ADR-0015) that returns the aggregate, a `BrandBound` JSON endpoint that only dispatches the query (no `Gate::authorize` in the controller), the Vue card under `resources/js/components/dashboard/`, and the slot registration. Series are one aggregate query each (`date_trunc` in the bucket's zone, filtered to the period). Before building, the time columns used get their indexes checked (`payments.paid_at`, credit notes' issue time, registrations' confirmation time, `brand_memberships.first_seen_at`, `messaging_messages` send time, community posts/comments/reactions, `gallery_images` creation); missing ones are added by migration.

## Out of scope

Per-user or operator-configured layouts; exports; real-time push (Reverb); comparison of arbitrary periods; Grafana/ops metrics (ADR-0059 stays separate).

## Testing

Per card endpoint and attention provider: capability (no capability → not offered, endpoint 403), brand isolation (a brand user never sees another brand's numbers), buckets in the brand time zone (an event at 23:30 local lands on the local day), empty period, "All brands" breakdown, currencies never summed. Platform: `DashboardPeriod` parsing/caps/fallback, failure guard (one throwing provider leaves the list intact), card filter by `canQuery`. Frontend (vitest): each chart's data table and empty state, `DashboardCard` states and polling pause, `PeriodPicker` URL handling.

## Risks

- Aggregates over long periods: bounded by the 24-month cap and indexes; trends cached.
- Polling load during an event: only live zones, 60 s, visible tabs only.
- The query-capability check (`ActionDispatcher::canQuery()`) arrives in 0.27.0; every card is built in its module's conversion step, so it reads through a Query from the start.
