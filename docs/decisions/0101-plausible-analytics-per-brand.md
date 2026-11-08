# ADR-0101: Visitor statistics: one Plausible site per brand, relayed through the brand's own host

**Status:** accepted (2026-11-08, operator; decision log Round 31,
D-ANA-01 … D-ANA-03; GitLab #90). Release 0.42.3. Builds on ADR-0001 (brands by
host), ADR-0053 (the environment switch of #68) and the CSP of #399. A later
change of engine or a consent dialog would amend this, not replace it.

## Context

Usage data cannot be collected backwards, and the number that matters before a
ticket sale is where people drop out of the funnel between choosing a seat and
paying. The operator runs a self-hosted Plausible CE (`https://plausible.example.org`)
whose current tracker is site-specific: `/js/pa-<id>.js`, the domain baked in. The
Konventix website already uses it through an nginx relay under `/site/`.

Three constraints: the page's CSP is `'self'` plus a nonce and must stay so;
blockers of third-party hosts are the rule in this audience and would skew the
funnel; and no id of a user, ticket, order or registration may reach the tool.

## Decision

1. **One site per brand (D-ANA-01).** A brand stores the public id of its site's
   tracker (`brands.analytics_script_id`, shape `pa-…`, validated; it names a file
   and is no secret). It is set on the brand's page in the console, in a card of
   its own, through `UpdateBrandAnalytics` under `platform.manage-brands`, audited
   as `platform.brand-analytics-saved`. The card shows only where the installation
   has a Plausible URL.
2. **Off unless asked.** Two switches: `PLAUSIBLE_URL` (no default) and
   `PLAUSIBLE_ENABLED`, which defaults to "this is a production instance", asked
   of `DeploymentEnvironment` like the ribbon (#68). Dev and staging stay silent
   even with a restored production database; staging can be switched on to test.
   Off means no tag, no relay routes (404) and a null `analytics` prop.
3. **Only the brand's site as visitors see it (D-ANA-02).** The prop and the tag
   exist only where a brand resolves: never the console, the API host or the MCP
   host. Event pages, shop, registration, cart, checkout, a visitor's own tickets
   and account pages are counted.
4. **Relay on the brand's host (D-ANA-03).** `GET /site/s.js` serves the tracker
   (fetched from the instance, cached six hours per site, a stale copy kept for a
   week, 502 if there is neither); `POST /site/e` passes events to `/api/event`.
   Both are in the `lean` group (no session, no cookie, no CSRF), unnamed, and 404
   when analytics is off for the brand. The event relay caps the body (4 KB),
   keeps only Plausible's own keys, cleans the URL, pins the site to the one
   named in the brand's tracker, forwards the visitor's `User-Agent` and real
   address (`X-Forwarded-For`, trusted-proxy aware), uses 2 s and 3 s timeouts,
   never queues or retries, and is limited to 600 events a minute per address (a
   LAN shares one).
5. **Masked URLs.** The server computes each page's path from its route pattern:
   every parameter becomes `:name`, except a parameter on the allow-list in
   `UrlMasker::PUBLIC_SLUGS` (event, page, news, policy, shop, venue, gallery,
   FAQ and competition slugs) whose value is slug-shaped and not ULID-length.
   The browser adds only `utm_*` and `ref`. `AnalyticsMaskingTest` walks every GET
   route, so a new route cannot leak. The tracker's own `location.href`, internal
   referrers, outbound links, downloads and form telemetry are overridden or off.
6. **Goals are decided on the server** and travel as data on the `analytics`
   prop, so the frozen checkout pages are untouched and a reload cannot repeat a
   one-time goal:

   | Goal | Fires | Properties |
   |---|---|---|
   | Event page | a pageview goal in Plausible on the path `/events/*` (the masked path of `event.show`); no code | |
   | Ticket selection started | the registration form renders (`registration.show`, path `/events/:event_ulid/register/:type`), once per path visit | none |
   | Seat chosen | a seat pick is saved (`SeatPickController::store`, `AdmissionSeatController::store`), on the next page, once | none |
   | Checkout started | the second checkout step renders (`commerce.cart.confirm`, `commerce.pay.confirm`, `commerce.pay.order.confirm`) | none |
   | Purchase completed | `commerce.mine.show` renders an order that is paid, was paid after this session began a checkout (within 2 h), and has not been counted | revenue: amount and currency, if above zero |

   "Checkout started" is the confirmation page, not the click on the provider:
   the click leaves the site before any script could report it. "Purchase
   completed" is counted once per order (a cache key of 90 days); an order a
   webhook settles after the visitor left, a bank transfer settled later, and an
   order opened from the mail link in another session are not counted. The
   funnel therefore under-counts purchases slightly; it never double-counts.
7. **Privacy.** Plausible sets no cookie and stores no personal data; the relay
   adds none. The cookie registry and dialog have only the categories necessary
   and functional, so no entry is added. The privacy policy (content the operator
   edits per brand) names the tool.

## Consequences

- Setting up a brand: create a site per brand domain in Plausible, add the goals
  (custom events by the names above, a pageview goal for `/events/*`; enable
  revenue for `Purchase completed`), copy the tracker id into the brand's card.
- Production needs `PLAUSIBLE_URL=https://plausible.example.org` (the chart's
  `extraEnv`) and the trusted-proxy setting that makes `X-Forwarded-For` the
  visitor's address.
- A funnel by event needs the event in the path; the registration path carries
  the event's ULID masked, so the per-event split comes from the event page and
  from `utm_*`/`ref`, not from the later steps.
