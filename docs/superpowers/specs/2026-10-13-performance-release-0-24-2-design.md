# Performance release 0.24.2 — design

**Status:** approved scope (operator, 2026-10-13: "sounds good for 0.24.2", "go on with 0.24.2").
**Evidence:** load test #454 — `tests/Load/results/2026-10-12-*` (round 1, 0.24.0) and
`tests/Load/results/2026-10-13-*` (round 2, 0.24.1: error-free, p95 10–28 s at 1000 buyers,
≈ 0.35 CPU-s per request, ≈ 18 SQL statements per request, product stock row lock up to 19.7 s).
**Predecessor:** `2026-10-12-performance-release-0-24-0-design.md` (BrandCache, guest page cache,
pooler, Valkey split).

## 1. Goal

Make the request path cheaper and stop single-row lock queues, so the next dev load test passes
tier 1000 (landing/event page p95 < 300 ms, checkout start p95 < 2 s, 0 server errors, error rate
< 1 %) and reaches higher tiers. Everything is measured again with the same k6 run.

## 2. Principles (apply to every item)

1. **Where cached data lives.** Cross-request data lives in Valkey through
   `Konventix\Platform\Caching\BrandCache` (`remember`, `rememberGlobal`, `bump`, `bumpGlobal`;
   plain arrays/scalars only, never models or Data objects; null is never stored; fails open via
   `CacheOutage`). Request-local repetition is removed with a **per-request memo** (a service bound
   `scoped`, or Laravel's `once()` only if Octane flushes it between requests — verify). **No
   static/in-process caches** (Octane), except deploy-immutable values that already exist.
2. **Scoped versions.** Brand-wide `bump()` evicts every cached value of the brand *and* its guest
   pages. Domain data that changes more often than brand settings (events, registration types,
   products, policies, programme) gets a **scope version** inside the brand:
   `BrandCache::rememberIn($brandId, $scope, $key, $callback, $ttl)` and
   `BrandCache::bumpScope($brandId, $scope)` (scope e.g. `event:{id}`, `shop`, `policies`,
   `settlement`). The value key contains brand version + scope version; a brand bump still
   invalidates everything. Same atomic generation rule as `bump()` (Lua: start-if-missing, incr).
3. **Invalidation after commit.** Every bump runs in `DB::afterCommit` (as `InvalidateBrandCache`
   does). Observers on the source models, plus explicit bumps where writes bypass Eloquent
   (query-builder updates).
4. **TTL is a safety net, not the mechanism**, except where stated (volatile counts).
5. **Volatile numbers never bump.** Attendee counts, sold counts, stock, quota remaining, live
   competition state: short TTL keys (2–30 s) or live reads. Never bump a brand or scope on a sale.
6. **Never cached:** authorization (roles, permissions, console scope membership); a user's own
   consent state as "accepted" beyond the request; quota and stock as an arbiter (the database
   decides, cached numbers are display-only); secrets/credentials; anything per user in a
   brand-wide key.
7. **Legal texts:** brand-level policy resolution may be cached; policy *version state* (`state`,
   `effective_at`, `requires_consent`) is either read live or cached with a TTL capped at the next
   `effective_at` of any version in scope, and bumped on every Policy/PolicyVersion/PolicyBinding
   write. A newly published text must apply on the next request.
8. **Every cached reader has a test** for hit, miss and invalidation (write → next read sees it),
   and hot paths keep/adjust their query budgets (0.24.0 Task 6).

## 3. Items

IDs follow the audit list given to the operator.

### Slice 1 — rush-critical write path and polling

- **S1 Product stock lock** (`commerce/src/Actions/AddProductToCart.php:60`). Same treatment as
  the quota in 0.24.1: no long-held `FOR UPDATE` on the variant row. Consume stock with one
  conditional UPDATE (`stock_consumed + n <= stock` or the model's actual columns) as late as
  possible in the transaction. The #233 lock order (variant → cart → line) must stay deadlock-free
  for every path that touches both a variant and a cart (add, remove line, expire cart sweep,
  checkout): either keep variant first but shrink what runs while it is held, or move to a new
  documented global order and change all paths consistently. `StockExhausted` still emitted;
  `StockExhaustedException` still thrown when sold out; cheap pre-check before work. Tests as in
  0.24.1 (`SubmitRegistrationQuotaLastTest`, `QuotaLockOrderTest`).
- **A1 Waiting-room status poll** (`/waiting-room/status`, polled every 5 s by every queued
  visitor). Own lean middleware group: no session, no CSRF, no Inertia, no locale/appearance;
  brand from the cached host map; ticket from the signed cookie. One Lua script returns depth,
  rank, admission state (+ redirect URL when admitted). Queue depth cached 1–2 s (or written by
  the admission batch). `Cache-Control: no-store`. Behaviour and JSON shape unchanged.
- **A4b Mail and projections out of the submit transaction.** `MailOnRegistrationSubmitted`
  and the `RegistrationSubmitted` projections that need not be synchronous run `afterCommit`
  (queued or `ShouldHandleEventsAfterCommit`); the 1,998 synchronous `messaging_messages` inserts
  per 1000 buyers leave the request.

### Slice 2 — every-request lookups

- **B7 Pennant feature map** per brand (`ModuleGate::isActive`, `EnsureModuleIsActive`,
  `EnsureFeatureIsActive`, waiting-room gate, `SlotRegistry`): one cached map of all defined
  features for the brand; existing Pennant events bump. 14,729 queries per burst today.
- **B8 Brand and Operator rows**: `BrandHostResolver::brandForHost()` / `operatorForHost()` follow
  the cached host map with `Brand::find` / `Operator::find` (28,005 and 8,096 per burst). Cache
  the row attributes as arrays and rehydrate (`newFromBuilder`) once per request into the
  request-scoped lookup; also find and fix the remaining per-request `operators` read.
- **B9 Policies**: `Policy::inheritedBy()` resolution per brand (22,058 per burst, ≈ 3 per
  signed-in request) — `rememberIn(brand, 'policies')` + per-request memo in `OutstandingConsents`
  / `PolicyResolver`; consent `policy_versions` checks (11,988) memoised per request; principle 7.
- **B10 Cart badge** (`CartSummary::countFor`): computed once per request (memo), shared by the
  Inertia share and the nav entry.
- **B11 Avatar URL** (`AvatarUrlResolver::forUser`): per-user key `avatar:{brand}:{user}` 10 min,
  forgotten on avatar change; resolve thumb/original in one media read.
- **B12 Theme choice and date format**: `UserThemeChoice` per-user key (forgotten on save);
  `OperatorDateTimeFormat` bound scoped and fed from `BrandOperatorPreferences`.
- **B13 api_host**: `RestrictApiHost` static memo → `rememberGlobal('api-hosts')`; Operator
  `api_host` change bumps global; `/up` stays fail-open (try/catch, no DB/Valkey requirement).
- **C19 Media references**: `MediaLibrary::referenceFor` per-request memo; callers that loop use
  `urlsFor` in batch (venues, sponsors, galleries).
- **Spatie roles/permissions** (6,993 each per burst = once per signed-in page): leave live
  (principle 6); only remove repeated loads within one request if any (`unsetRelation('roles')`
  in `ResolveConsoleScope`).

### Slice 3 — purchase path

- **A2 Shop pages**: guest page cache for `/shop` and `/shop/{slug}` when the waiting-room gate
  would admit anyone (gate off or brand not queueing); signed-in: product DTO per brand/locale in
  `rememberIn(brand, 'shop')`, stock/sold-out fields live (or ≤ 5 s); bump on Product,
  ProductVariant (price, name, image, publish) and tax settings. `ProductPageUrls::forVariantIds`
  → cached slug map in the same scope.
- **A3 Checkout legal texts**: `CheckoutLegalTexts::forBrand` + `ConsentContribution::propsFor`
  brand-wide part cached in `rememberIn(brand, 'policies')` (principle 7), per-request memo for
  the 2–4 repeats on cart/confirm/checkout; the user's consented ids stay live.
- **A4 Registration form**: type, entry conditions, alternative type name, end price per
  `type_id` in `rememberIn(brand, 'event:{eventId}')`; `maxQuantity` live; bump on
  RegistrationType, EntryCondition, pivot changes, price declaration.
- **A5 Settlement accounts**: offerable accounts per brand (id, provider, label, bank-transfer
  display details — never credentials) in `rememberIn(brand, 'settlement')`; `isOffered()`
  evaluated at call time; `cartIsProductsOnly` derived from loaded lines; one lookup per request.
- **A6 Cart pricing**: `CartPricing::price` takes the lines/variants/products the controller
  already loaded (no second load).

### Slice 4 — browsing, console, background

- **C14 Event page** (`EventLandingController::show`): event + days + venues + offers + sponsors
  + shop card per event in `rememberIn(brand, 'event:{id}')` (TTL 60 s), attendee count separate
  30 s key, viewer-dependent bits live; venue/sponsor media via `urlsFor`.
- **C15 Landing/static page blocks**: rendered block array per page+locale (60 s) for signed-in
  viewers, excluding viewer-dependent blocks; footer columns reuse it.
- **C16 Programme**: `ProgrammeBuilder::forEvent` per event+locale; bump on agenda/track changes.
- **C17 Tournament pages while polling**: public part 10–15 s, rendered Markdown cached per
  competition; viewer part live.
- **C18 Seat plan availability**: free/booked map per plan 2–5 s; viewer's own seats live.
- **D20 Console shell**: operator brand list and running/open event lists per operator
  (`rememberGlobal('console:{operatorId}:…')`, bump on Brand/Event/Operator writes); bulk-load
  brands for module gating; roles stay live.
- **D21 Console CSP media origins** for multiple brands: cached per operator.
- **E22 Metrics snapshot**: `metrics:snapshot` scheduled job (every 30–60 s, `onOneServer`,
  `withoutOverlapping`) computes all module gauges once into Valkey; `/metrics` reads the
  snapshot (missing snapshot → no row), like the competition board gauges; dedupe the two
  deferred-order queries and drop the per-brand consent subject pluck from the scrape path.
- **E23 Scheduler**: waiting-room tick uses the feature map; 15-minute sweeps offset from the
  heavy minute jobs; invoice PDF on a low-priority queue, admission batches on a high one.

### Profiling (P1)

Before Slice 2 lands, profile one signed-in **ticket form** and one **cart** request on the
prod-local rig (`compose.prod-local.yaml`, image built from the branch, SPX or Excimer installed
**only in a throwaway rig image**, never in the shipped image — no dependency change) and record
where the ≈ 0.35 CPU-s per request goes (framework boot per request, middleware, Inertia
serialisation, Data hydration, translation, Vue SSR off). Findings become tasks in this release if
they are cheap, otherwise an issue.

## 4. Rollout and measurement

Same as 0.24.0/0.24.1: develop, push per slice, release 0.24.2 (app; chart only if values
change), dev via 0.x, then the k6 tiers 1000 → 2500 → 5000 → 10000 with the
`pg_stat_statements` before/after diff, results to `tests/Load/results/` and #454; staging
afterwards. Revert the dev waiting-room `ipCap` raise after the last tier.

## 5. Out of scope

bcrypt cost (operator: kept in the measurement); a separate shop worker pool (measure first);
sharded quota rows or a Valkey counter (not needed after S1/0.24.1); Vue SSR.
