# Platform — Specification

> Stable document. Describes what this module *is*. Task tracking lives in
> `TODO.md`.

## Purpose

Platform is the module every other module is wired into. It owns the operator
and its brands, resolves the brand from the request host, and holds everything
that is per-brand rather than per-event: design tokens, module activation,
navigation, UI slots, and the static pages a brand publishes on its own domain.
It absorbs LanCore's Theme and EventContext domains together with the central
wiring that used to live in a 408-line `AppServiceProvider` — but it holds that
wiring as *registries other modules contribute to*, never as knowledge of what
those modules contain (ADR-0003, lessons-from-lancore #3).

## Owns

- **Operator and Brand.** Operator data lives in database rows, not config, so a
  future multi-operator mode needs no schema archaeology (ADR-0001). A brand has
  one or more domains, a theme, an activation set, and its own static content.
- **Brand resolution.** The middleware that maps request host to brand, the
  container binding that makes the resolved brand available, brand-scoped
  sessions, and the serialization of brand context into queued jobs and its
  restoration in workers.
- **Brand scoping mechanics.** The `BelongsToBrand` trait — global scope plus
  automatic `brand_id` assignment on create — and the named
  `withoutBrandScope()` escape hatch behind an operator-level capability
  (ADR-0010). Other modules use the trait; they never reimplement it.
- **Theming.** Themes (ADR-0074, superseding ADR-0008's injection): the
  semantic token vocabulary in `resources/css/app.css` — colours, shape
  tokens for controls/surfaces/overlays, body and heading fonts — the v3
  theme document (`Data\ThemeDocumentData`), its validation
  (`Theming\ThemeDocumentValidator`: ADR-0008/0055 contrast, shape ranges,
  fonts on the list), its compilation into a content-addressed stylesheet
  (`Theming\ThemeStylesheet`, `Actions\CompileThemeStylesheet`) served
  immutable from `/theme-assets/…`, the operator's theme catalogue and font
  list, each brand's brand theme and theme settings (default, offered
  themes, generation), members' per-brand choices
  (`user_theme_choices`), and the head loader: the server links the one
  stylesheet a page starts with, a small inline script falls back on a load
  error and follows later changes (`resources/js/lib/themePicker.js`,
  `Theming\ThemeHeadScript`).
  Components consume tokens and never reach past them to a palette value or
  a raw shape utility.
- **Plugin registry.** Module discovery, the base `ModuleServiceProvider` every
  module extends, and the `ensure-module` route middleware, the
  `ensure-feature:{name}` alias for a per-brand feature with no module
  gate behind it (ADR-0047), and `Features\BrandFeatureRegistry` — what
  `ModuleServiceProvider::registerBrandFeatures()` fills and the brand
  page's Features card renders.
- **Pennant gating.** Feature definitions registered by each module at boot,
  per-brand activation state as data, and the four enforcement points: routes,
  navigation, UI slots, listeners (ADR-0003).
- **The waiting-room gate contract and its route alias** (ADR-0047 point
  5). `WaitingRoom\WaitingRoomGate` (`guard(Request): ?Response`) and the
  `ensure-waiting-room` middleware alias, registered beside
  `ensure-module`/`ensure-feature`. Platform binds nothing — Commerce's
  provider binds the one real implementation — so the middleware resolves
  the gate from the container lazily and degrades to a harmless
  pass-through when nothing is bound, a state a module applying the alias
  (Registration's public form, alongside Commerce's own `/shop`/`/cart`)
  must never be broken by. `Features\BrandFeature`'s
  `settingsComponent`/`settingsProps` is the related extension point a
  feature with its own settings uses to add a card to the brand edit
  page — a registered Vue component name plus a closure over the
  route-bound `Brand`, resolved only while the feature is active;
  deliberately not a `SlotRegistry` slot, since that registry's feature
  gate reads the request's *ambient* resolved brand, which the admin host
  never has (ADR-0029).
- **Navigation registry.** Modules contribute entries; Platform filters them by
  active feature and by permission at render time, so no component holds a list
  of modules (lessons-from-lancore #10). An entry may carry an optional
  **badge**: a count the shell renders beside the label, declared as a
  closure and resolved only when `NavigationItem::toArray()` serialises the
  entry for one request (D-SUP-13, Support's open reports is the first). A
  number in its place would be the number the worker saw at boot and would
  never move again — the registry is a singleton, registration happens once
  (ADR-0003), and the closure must resolve its own scoped bindings when it
  runs. `null` means the entry has no badge; `0` means it has one with
  nothing waiting, and the shell renders neither.
- **Personal operator-console navigation state.** Per-user pinned admin
  favorites (`admin_favorites`) and the order the user dragged them into
  (ADR-0042). Registry order is Platform's; *this* order is the user's, and it
  is server-persisted so it follows them across browsers. Transient view state
  — which nav groups are expanded — stays client-side and is not data.
- **UI slot registry.** Named slots modules render into, gated per brand.
- **The live-event hub** (design 2026-09-22, D-HUB-04/D-HUB-06). Platform owns
  the shell, so it owns the place an admitted participant sees on the day.
  - `Hub\HubRegistry` with `Hub\HubCard` and `Hub\HubLink` — the navigation
    registry's sibling: modules register their event-day cards and links at
    boot and Platform filters them per viewer by module gate and capability
    (ADR-0003, ADR-0013). A card carries a **payload closure** and a link a
    **URL closure**, never a value: what a card shows is a fact about one
    member at one event, so it is resolved inside the request, and only for
    the entries the operator's layout keeps. `Hub\HubCatalogue` is the read
    side Event's layout editor calls — Event asks Platform what the registry
    holds; Platform never calls Event.
  - `Hub\ActiveEventContext` — which running event the signed-in member is
    admitted to on this brand, answered from `platform_hub_access` and cached
    under `hub-access:{brand}:{user}` for ten minutes, memoised per request and
    per viewer. It is what the shared `activeEvent` prop and the topbar pill
    are built from. A guest costs nothing: no cache read, no query. A member
    costs that read plus one `hub-layout:{event}` read per active event —
    `hubReplacesHome` rides on `ActiveEventData` so the topbar and
    `StaticPageController::home()` decide the home switch from one answer, and
    it is deliberately not baked into the per-member key, which nothing
    forgets when a layout changes.
  - Two projections, both rebuildable by replay and neither of them a source
    of truth: `platform_hub_access` (`Models\HubAccess`) from Admission's
    four participant events, and `platform_hub_layouts`
    (`Models\HubLayout`, read through `Hub\HubLayoutResolver`,
    `hub-layout:{event}`) from Event's `EventHubLayoutChanged`. Platform reads
    neither module's tables (ADR-0004).
  - The page and the routes: `Hub\HubPage` builds the hub for both of them —
    `/live` (`platform.hub`, behind `auth` and the `ensure-active-event`
    middleware) and, when the operator set `hub_replaces_home` for the event,
    the brand's `/` for an admitted signed-in member. `/home` (`home.plain`)
    then keeps the plain brand home reachable. One contributor's failing
    closure costs its own card, never the page.
  - What Platform does **not** own here: who was let in (Admission's presence
    and access window) and how a given event's hub is composed (Event's
    `event_hub_layouts`). It holds copies of both, fed by their events.
- **Target registry** (`Targets\TargetDirectory`, ADR-0066 §7.3,
  D-CPL-11). A boot-time registry in `SlotRegistry`'s shape that answers
  "name these ids for a picker": each owning module registers a
  `Targets\TargetProvider` for the kinds it owns from its own
  `registerTargetProviders()` hook — Event registers `event`, Registration
  `registration_type` and `entry_condition`, Commerce
  `settlement_provider`. It exists so a console can label a foreign entity
  without reading its table (ADR-0004); Compliance's policy-binding editor
  is the first caller. **Platform names no policy**: the kinds are generic,
  the options are `Data\TargetOptionData` (kind, id, label, group), and an
  id nobody can name answers null rather than throwing, because a target
  that has been deleted must stay renderable and removable. Bound
  `singletonIf` beside `Legal\PublicLegalTexts`, with the empty registry as
  its own honest default.
- **Block-based CMS for brand static pages.** Page and block models, publication
  state, and the block-type registry that modules register their own block types
  into. This covers a brand's own pages — landing page, imprint, info pages —
  not editorial content. A page carries a **visibility** (`public`,
  `members`, `registrants`; `Enums\PageVisibility`) that `Pages\PageAccess`
  enforces on `/pages/{slug}` — a refusal is a 404, never a login redirect —
  and on the `/` home branch, where a refused viewer gets the Welcome
  fallback. "Registrants" is answered through **`Pages\RegistrantAudience`**,
  a contract Platform owns and binds nothing to: Registration binds the one
  implementation against its own `registrations` table (the same inversion as
  `WaitingRoom\WaitingRoomGate`), and with nothing bound the answer is "no"
  for everyone — fail closed.

  **The block contract.** A module contributes a block type from its own
  `registerBlockTypes()` hook (ADR-0003); Platform keeps no list of other
  modules' blocks and learns everything about a type from the interfaces it
  implements beside `Blocks\BlockType` (key, module, component, data class):
  - `ResolvesBlockProps` — the props are computed server-side, inside the
    owning module, from the stored payload (an event ULID becomes a name and
    a schedule).
  - `HasBlockEditor` — the type appears in the composer with a label, an
    editor component and a fresh payload.
  - `ViewerIndependent` (D-PLT-15) — the resolved props read nothing of the
    viewer: no user, session, role, consent or capability, and no draft that
    only an editor would see. Only such a type is rendered once per window
    by `BlockCompositionRenderer::renderCached()` and shared by every viewer
    of the brand (static pages and footer columns alike); any other type is
    kept as a placeholder and resolved live on each request. Opt-in on
    purpose: a type nobody classified costs speed, never a leak between
    viewers. The marker replaced the renderer's central allow-list of keys;
    `BlockCompositionCacheTest` pins that every key on that list still
    declares it and that no gallery block does.
  - `LimitsCacheTtl` — the rendering goes stale at a known moment (a sale
    opening): on a viewer-independent type the shared rendering is kept no
    longer than `cacheTtlFor()`, and on any type the guest page cache keeps
    the page fresh no longer than that either (below).
  - `RendersGuestForm` — a guest can post from it, so a page holding it is
    never stored by the guest page cache.
  - `ProvidesEditorContext` (D-PLT-15) — the editor needs options of the
    type's own module beyond the shared context (`brandId`, `media`,
    `events`): the registration types of each event, the seat plans of each
    event, the competitions of each event. `editorContext(BlockEditorTarget)`
    returns the type's own Data object (or null for nothing to offer);
    `Blocks\BlockEditorContexts` collects it on the static page editor and on
    the footer column editor, only for the types that composer offers, with
    the composition's brand in context (`BrandContext::withBrand()`, so a
    `BelongsToBrand` read narrows to it on the admin host; the target's
    `brandId` is null for an operator-wide footer column). The result travels
    as `context.options[<key>]` (`Data\Blocks\BlockEditorContextData`), and
    `BlockComposer.vue` hands each editor only its own entry as the `options`
    prop, typed by the editor with `BlockEditorProps<Payload, Options>`
    (`resources/js/types/blocks.ts`). A provider that throws is reported and
    costs its own options, never the editor page.

  A new block therefore declares, in its own module: the payload Data class,
  `ResolvesBlockProps` when it reads anything, `ViewerIndependent` only when
  the answer is the same for every viewer, `LimitsCacheTtl` when it flips on
  the clock, and `ProvidesEditorContext` when its editor needs choices.
- **Per-brand caching** (spec 0.24.0 §4a/§4b, D-PLT-15). `Caching\BrandCache`
  holds what every request reads, under a per-brand version (and per-scope
  versions inside it) that a write bumps, with the release in every key.
  Expiry is stale-while-revalidate: a value is fresh for its TTL and kept for
  a short grace beyond it (`BrandCache::STALE_SECONDS`, at most the TTL); the
  first reader past the TTL that wins the value's fill lock
  (`brand-fill:{key}`, on the store's lock connection, never waited for)
  recomputes it, and every other reader meanwhile gets the stale value — a
  hot key expiring under load is one computation, not one per request in
  flight. A bump changes the key, so a stale value never outlives a write; a
  value unread for its whole grace, and every value right after a bump, is
  computed like any miss (accepted, as for the guest page cache).
  `Caching\GuestPageCache` stores whole pages for guests with the same
  stale-while-revalidate shape; whatever rendered the page may shorten its
  freshness for that request (`GuestPageCache::limitTtl()`), and
  `BlockCompositionRenderer` does so for a composition holding a
  `LimitsCacheTtl` block — the guest TTL is the shorter of the route's and the
  composition's remaining window, so a sale start reaches a guest on time.
  Both fail open (`Caching\CacheOutage`): with the cache instance or its lock
  connection unreachable, a reader computes directly and nothing is stored.
  Neither keeps request state outside the scoped `BrandCache` instance and
  the request's own attributes, so neither leaks between requests on an
  Octane worker.
- **The brand menu.** `brand_menu_items` (`Models\BrandMenuItem`,
  `BelongsToBrand`): the entries a brand shows in its topbar after the module
  entries the navigation registry contributes. One level of hierarchy —
  `page`, `url` and `parent` kinds (`Enums\BrandMenuItemKind`) — edited as
  a whole on the console (`UpdateBrandMenu`, replace-all like the footer,
  `platform.manage-brand-menu`). `Navigation\BrandMenu` resolves the rows for
  one viewer into the shared `brandMenu` prop beside `nav`: a page entry
  inherits its page's visibility and is dropped when the page is unpublished
  or not readable, and a parent left with no children is dropped with it, so
  the shell holds no visibility rule. The page editor's "Show in menu"
  shortcut is `SaveStaticPage`'s idempotent add/remove of a top-level entry.
- **Per-brand role administration.** Roles and their permission grants are data
  scoped by `brand_id` as the spatie team key, plus the `permissions:sync`
  command that projects every module's capability enum into permission rows
  (ADR-0013). Platform owns the mechanism, never another module's enum. Each
  module declares its own starting roles through the `defaultRoles()`
  provider hook (ADR-0045) — the same declare-only pattern as
  `registerBlockTypes()`/`registerSlots()`/`registerCookies()` — and Platform
  materializes them per brand. `Permissions\PermissionHolders::userIdsWithPermission()`
  is the read side: a pure query builder over spatie's own pivot tables (no
  Eloquent `Role`/`Permission` model, no Identity `User` import) that answers
  "which users hold this permission on this brand" — Commerce's operations
  notice (ADR-0048 point 3) is the first caller.
- **Cookie registry.** Every cookie the platform sets, declared by the
  module that sets it through the `registerCookies()` provider hook, so the
  cookie-settings dialog renders from that declaration and an undeclared
  cookie is a gap the dialog itself makes visible.
- **`operatorPresence`**, a shared prop: the operator behind the resolved
  brand — name, `legal_name` (the controller under Art. 13 DSGVO) and every
  brand of that operator with a link to its primary domain. Brand hosts
  only; null on the operator console (ADR-0029). Spread by the seven
  Fortify views and `SocialAuthController::complete()`, not shared
  globally — those pages pay the query, nothing else does (ADR-0054,
  #184).
- **The operator's date and time convention.** `date_format`/`time_format`
  on `operators` (#242), read by `Operators\OperatorDateTimeFormat` on the
  server — every mail and document that prints a human-facing date goes
  through it — and by `resources/js/lib/datetime.ts` in the browser via the
  shared `dateTimeFormat` prop, so an invoice, a dunning mail and a console
  table never disagree about how a date is written. **Words follow the
  language, digits follow the operator** (ADR-0088, D-PLT-19): a worded date
  (month names, weekdays, `dateStyle`) is always in the reader's language
  (`numberLocale(getActiveLanguage())`, `de_formal` as `de`), never in the
  locale a numeric pattern belongs to; the numeric pattern is the operator's
  — `DD.MM.YYYY`, `MM/DD/YYYY`, `YYYY-MM-DD` — or `automatic`, for both date
  and clock, which leaves the digits to the language (`08.09.2026 14:05` in
  German, `09/08/2026 2:05 PM` in English; Carbon `L`/`LT` on the server).
  A new operator starts on `automatic`; an existing one keeps its value. The
  server also words dates for what a person reads rather than files
  (`wordedDate()`, `wordedDateTime()`, `wordedRange()`, Carbon `ll` under
  `Locales::within()`, D-PLT-22) — today the event's time on the ticket PDF;
  invoices and credit notes stay numeric. **Event times** (ADR-0027) reach the
  browser as ISO 8601 instants with the event zone's offset plus the zone, and
  `formatEventDateTime()`/`formatEventRange()` word them on the event's clock
  (`dateStyle: 'medium'`, `Intl` `formatRange`, D-PLT-21), naming the zone by its
  short `Intl` name only when the viewer's own clock differs (D-PLT-20). The
  console settings page offers "Automatic (follows the language)" for both.
- **The instance version** (D-PLT-16, D-PLT-17, D-PLT-18, #568).
  `Environment\InstanceVersion` is the one reader of `app.version`,
  `app.commit` and `app.build_date` (`tests/Unit/InstanceVersionSourceTest`
  fails on a second one). The SemVer stays Helm's: the chart writes
  `APP_VERSION` at deploy time, and the image build bakes the other two in
  (`APP_COMMIT`, `APP_BUILD_DATE`, ISO 8601 UTC, plus the OCI labels
  `revision`, `created` and `version`); a build that passed none answers
  `dev` and null. There is no VERSION file, no `/version` endpoint and no
  meta tag. The service answers in two forms. **`full()`** is the exact
  value, for the console, support reports, the `konventix_build_info`
  gauge, the log context and the cache keys (`BrandCache`, `GuestPageCache`
  keep the *full* version: two patch releases of one minor must not read
  each other's entries during a rolling deploy). **`public()`** is
  Major.Minor of a SemVer (`0.34.2`, `v0.34.2` and `0.34.0-rc.1` all read
  `0.34`) and `dev` for anything that is not one — a commit hash included,
  because a hash names the build exactly, which is what the public form
  exists to avoid. Every brand-facing surface shows only `public()`: the
  `instance-version` footer block and the environment ribbon on a
  non-production instance. The exact version, the short commit and the
  build date reach the browser only as `admin.instance`
  (`Data\InstanceVersionData`), and only for a signed-in holder of
  `platform.access-admin`, never on the console's sign-in page; the console
  sidebar's footer (`AdminInstanceVersion.vue`) renders it.
  **The `instance-version` block** (D-PLT-18, #603) is how a brand's footer
  shows the version; `AppFooter.vue` prints none of its own and the shared
  `footer.version` prop is gone. `Blocks\Types\InstanceVersionBlock` is
  Platform's own type, `ViewerIndependent` (one rendering for every viewer,
  keyed by the full version like every brand-cache entry, so a deploy shows
  the new Major.Minor at once). Its stored payload is only an optional
  `prefix` (`Data\Blocks\InstanceVersionBlockData`, at most 30 characters;
  null or blank reads the localized "Version"); `resolve()` returns
  `InstanceVersionResolvedData` — the prefix and `InstanceVersion::public()`,
  never the patch level, the commit or the date. It is on the footer
  whitelist (`UpdateFooterColumns::FOOTER_BLOCKS`, the one list the write
  validates against and the footer editor offers) and, like `social-links`,
  also on a static page's composer: the registry offers every editable type
  on every composer, and the block leaks nothing a page could not show.
  `Footer\DefaultFooterVersion` places it where the old line was — the
  first operator-wide column with room (an operator-wide column shows on
  every brand of the operator), or a new heading-less column for an
  operator without one. The data migration
  `2026_10_29_100000_add_instance_version_block_to_the_default_footer_column`
  runs it for every existing operator (idempotent; `down()` takes the block
  out again), `konventix:install` for an operator it has just created, and
  the demo seed for the demo operator; it is never a recurring job, so an
  operator who removes the block has decided.
- **Interactions and the event audience** (ADR-0076, #408). Comments,
  reactions and reports for every module, keyed by a subject triple and
  stored in `interaction_comments`, `interaction_reactions`,
  `interaction_reports` and `interaction_subject_counters`. Modules register
  a `Interactions\SubjectType` (optionally `LimitsInteractions`,
  `HasSubjectOwner`); Platform enforces visibility, comment mode, throttling,
  counters (recounted, never incremented) and report resolution, and imports
  no module. A reported subject's module may offer two moderation verbs
  beyond comment hide/remove: `removeSubject` (optionally brand-aware through
  `ModeratesSubjectInBrand`) and a field reset (`ResetsSubjectFields`,
  resolution `fields_reset`, the choices from `SubjectDescription::$resettable`);
  `ReportResolved` audits the field names. `Audience\EventAudience` answers "is this user part of this
  event" from tagged contributors (Registration, Admission, Staffing), false
  when none is bound. `EventAudience::userIdsFor()` aggregates the contributors'
  `EventAudienceContributor::userIdsFor(eventId)` (who is part of the event,
  for coupon issuing, #440). `Audience\EventAttendance::attended(userId, eventId)`
  is the contract for "has this person attended" (Admission binds it from
  standing check-ins; unbound it answers false).
  `Audience\TicketHolding` answers "holds a valid ticket for this event"
  (D-PLT-23, ADR-0085) — `holds(userId, eventId)` and
  `admissionIdFor(userId, eventId)` — from contributors tagged
  `TicketHolding::TAG` (`TicketHoldingContributor`; Admission's, with
  D-CMP-40's rule), false/null when none is tagged, bound `scoped()` and not
  memoised. Narrower than `EventAudience`: a registration or a shift is not
  a ticket. `Fulfillment\PickupHandover` is how a device hands pre-ordered
  goods over without reading Commerce (ADR-0087 points 6 and 10, #607):
  `available()`, `lookup(brandId, eventId, code)` and `handOver(brandId,
  eventId, code, quantities, ageConfirmed, HandoverActor, expectedHandedOver)`
  over the one provider tagged `PickupHandover::TAG`
  (`PickupHandoverProvider`; Commerce's), bound `scoped()`, unbound it finds
  nothing and refuses as `unavailable`. Its payloads are the namespace's Data
  classes (`PickupHandoverViewData`, `PickupHandoverLineData`,
  `PickupHandoverResultData`, the `PickupHandoverRefusal` codes — TypeScript
  types for the entrance app, generated from `src/Fulfillment` — and
  `HandoverActor`, the device and its name tag). `Pricing\CouponQuote` is
  Registration's way to quote and reserve coupon codes without importing Commerce
  (`NoCouponQuote` by default; Commerce binds `CommerceCouponQuote`).
  `Pricing\PaymentMethodCatalogue::forBrand(brandId)` lists the payment
  methods a ticket type may enable as `Data\PaymentMethodOptionData`
  (`key`, `label`, `connected`) for the type editor (ADR-0091 point 5,
  #616); `NoPaymentMethodCatalogue` by default (the bare keys, none
  connected), Commerce binds `SettlementPaymentMethodCatalogue`. The keys are
  `Pricing\PaymentMethodKeys` — the connectable providers plus `invoice`,
  the vocabulary Registration validates a type's list against and Commerce
  reads back off a cart line.
  `Seating\SeatUnitLedger` (#611, ADR-0090) moves a registration's quota
  units to a row's new seat count inside the caller's transaction —
  `adjust(brandId, registrationId, seatUnits, changeId)` answers a
  `SeatUnitAdjustment` (`ok`, units before and after, a refusal code,
  `replayed`), refuses a growth no quota can take with nothing written and
  applies a `changeId` once (`NoSeatUnitLedger` by default refuses every
  adjustment as `unavailable`; Registration binds `RegistrationSeatUnitLedger`).
  `Seating\RowSeating` (#612, ADR-0090) is Registration's way to take a whole
  row for a row ticket inside its submission transaction without importing
  Resources: `fittingRows(brandId, eventId, resourceTypeIds, minSeats,
  maxSeats)` counts the completely empty fitting rows, `holdRow(RowHoldRequest)`
  takes the smallest one and answers a `RowHoldResult` (claim, row, label, seat
  count, hold deadline) or null, a deadlock left uncaught for the caller
  (`NoRowSeating` by default has no rows; Resources binds
  `ResourcesRowSeating`).
  `Sales\EventCapacity` (D-EVT-16, #623) is the `event-hero` block's way to
  show how full an event is without importing Registration:
  `forEvent(brandId, eventId)` answers `EventCapacityFigures` (`taken`,
  `total`, scalars; `percentTaken()` is the whole percent rounded down and
  capped at 100) or null — no ceiling, not listed publicly, no registration
  types (`NoEventCapacity` by default knows no event; Registration binds
  `RegistrationEventCapacity`, the `ticket-stats` block's event-wide row).
  Small enough to need no ADR of its own: it is `RowSeating`'s pattern
  (ADR-0004, Platform owns the contract and a fail-closed default,
  `singletonIf`).
  `Users\UserDirectory::idsForEmails()` matches e-mail addresses to accounts
  (Identity implements it).
- **The sponsor contracts** (0.23.4, competition sponsors and prizes design D-CSP-04, D-CSP-08) — `Sponsors\SponsorDisplay` (Sponsoring binds it; `NoSponsorDisplay` is the default: nothing to show) and `Sponsors\SponsorUsage`, which adds up the `SponsorUsageCounter`s modules tag with `SponsorUsage::TAG` (Competition's prizes), so Sponsoring's delete guard never reads another module's table.

## Does not own

| Nearby concept | Owned by |
|---|---|
| Events, event lifecycle, venues | Event |
| Users, authentication, sessions, 2FA, social login | Identity — Platform only supplies the brand context a session is scoped to |
| Capability catalogues (`src/Enums/Permission.php`) | each module, for what it owns (ADR-0013) |
| Editorial content: news, announcements, comments, publishing workflow | Content — Platform's CMS covers brand static pages only |
| Policy documents, consent records, audit trail, retention rules | Compliance — Platform renders the privacy page, the policy version behind it is Compliance's |
| Mail templates, delivery, notification inbox | Messaging |
| Per-brand invoice number ranges, PSP account connections | Commerce (ADR-0006, ADR-0007) |
| Registration types, quotas, access rights | Registration and Admission |
| Seats, rooms, booths and their bookings | Resources |

The distinction that keeps drifting: *brand-scoped* is not the same as *owned by
Platform*. Nearly everything in the system is brand-scoped. Platform owns only
what describes the brand itself.

## Public contract (events)

Events are the only way other modules may react to this one (ADR-0004).
Payloads carry ULIDs and scalars — never Eloquent models.

A row is a proposal until its event class lands; `BrandCreated` is the first
that has, and it is binding.

| Event | Emitted when | Payload | Status |
|---|---|---|---|
| `BrandCreated` | A brand is created under an operator — raised by `Actions\CreateBrand` *after* its transaction commits, so a consumer writing brand-owned rows of its own is not rolled back underneath it. Paths that build a `Brand` row directly (`konventix:install`, the dev and demo seeders, the factory) do not raise it; a consumer that cannot live without provisioning backfills those on the deploy path, as Admission's `admission:rotate-signing-key --all` does for the entrance signing key (#287) | `brand_id`, `operator_id`, `slug`, `name` | implemented |
| `BrandRenamed` | A brand's public name or slug changes | `brand_id`, `slug`, `name` | proposed |
| `BrandDomainAdded` | A domain is attached to a brand | `brand_id`, `domain`, `is_canonical` | proposed |
| `BrandDomainRemoved` | A domain is detached from a brand | `brand_id`, `domain` | proposed |
| `BrandThemeUpdated` | A token set is saved and passes contrast validation | `brand_id`, `token_set_version` | proposed |
| `BrandArchived` | A brand is taken out of service | `brand_id`, `archived_at` | proposed |
| `ModuleActivated` | A module's feature is switched on for a brand | `brand_id`, `module_name` | proposed |
| `ModuleDeactivated` | A module's feature is switched off for a brand | `brand_id`, `module_name` | proposed |
| `StaticPagePublished` | A block-based brand page goes live | `brand_id`, `page_id`, `slug`, `published_at` | proposed |
| `StaticPageUnpublished` | A brand page is withdrawn | `brand_id`, `page_id`, `slug` | proposed |
| `RoleGrantsChanged` | A brand role's permission grants are edited | `brand_id`, `role_id`, `role_name` | proposed |
| `AdmissionLockRequested` | **Dispatched by an origin module, not by Platform** (ADR-0085): its record — a competition entry, a pickup order — rests on this person keeping this ticket. Declared here so that Admission listens to one event whoever asks; the origin dispatches it after its own commit, and Admission's synchronous listener locks the admission or answers `AdmissionUnlocked` (`refused`) | `admission_id`, `brand_id`, `event_id`, `holder_user_id`, `origin_module`, `reason`, `reference_id`, `label` | implemented |
| `AdmissionLockReleased` | **Dispatched by an origin module** (ADR-0085): it gives up its lock — one admission's, or with `admission_id` null every lock of the reference. Admission answers `AdmissionUnlocked` (`released`) per removed lock | `brand_id`, `origin_module`, `reference_id`, `admission_id` (nullable) | implemented |

Activation materializes the module's default roles directly (ADR-0045); the
remaining events stay proposed until a consumer outside Platform needs them.

`BrandResolved` is deliberately absent. Resolution happens on every request;
publishing it would invite queued listeners on the hot path. Modules read the
resolved brand from the container instead.

## Consumes

Events from other modules that this module listens to, and the read models it
maintains from them.

| Event | Owning module | Why |
|---|---|---|
| `ParticipantAdmitted` | Admission | `Listeners\ProjectHubAccess` writes the `platform_hub_access` row that makes the pill and `/live` appear, and forgets the member's cache key. The event carries the event's name, slug and day label, so nothing else has to be looked up |
| `ParticipantPresenceChanged` | Admission | Same listener: moves `on_site` on the row. A badge, never a gate (D-HUB-02) |
| `ParticipantAdmissionReplaced` | Admission | Same listener: the holder lost one admission and another of theirs survived, so access is unchanged and only the mirrored `admission_id` moves. Resources' hub seat link is built from that id, so a stale one points at a revoked admission |
| `ParticipantHubAccessEnded` | Admission | Same listener: removes the row — a row without access says nothing this table is for — whatever ended it (day, event, revocation) |
| `EventHubLayoutChanged` | Event | `Listeners\ProjectHubLayout` writes `platform_hub_layouts` and forgets `hub-layout:{event}`, so the hub page reads the operator's composition from Platform's own table |

Platform sits at the bottom of the dependency graph, and for everything that
describes a brand that is still absolute: modules contribute to its registries
at boot; they do not push state into it at runtime.

The live hub (design 2026-09-22) is the one deliberate exception, and it is
worth being precise about why it is not the inverted dependency this section
used to forbid outright. The shell has to answer, on every request, whether the
signed-in member is admitted to a running event — and it may not read
Admission's or Event's tables to find out (ADR-0004). The inversion would be
Admission or Event *writing into* Platform, or Platform querying their models;
a read model Platform maintains from their published events is neither. It
knows nothing about what those modules contain, only what their event payloads
carry, and dropping both tables and replaying rebuilds them.

Be clear about what this costs, because the sentence above it is now literally
false at the source level: `PlatformServiceProvider` and the two listeners
`use Konventix\Admission\Events\Participant*` and
`Konventix\Event\Events\EventHubLayoutChanged`, so Platform's *code* — not
just its runtime behaviour — names two modules that sit above it, and neither
could be removed from a build without Platform failing to boot. Event classes
are the narrowest possible coupling (ULIDs and scalars, no models, no
services), and that is the trade that was taken; it is still a trade.

**ADR pending.** This exception is recorded here and in the live-hub design
(`docs/superpowers/specs/2026-09-22-event-hub-design.md`), not yet in an ADR —
writing one is a follow-up after the hub branch merges, and until it exists
this section is the decision of record.

The bar stays exactly that high: a listener here that is not maintaining a
Platform-owned read model from another module's public event is a design error.

## Capabilities

Declared in `src/Enums/Permission.php`. Roles that grant them are per-brand
data, not code (ADR-0013).

Proposed catalogue: `ViewBrands`, `ManageBrands`,
`ManageBrandTheme`, `ManageModuleActivation`, `ViewStaticPages`,
`ManageStaticPages`, `ManageBrandMenu`, `ManageThemeCatalogue` (operator-only: the catalogue and
the font list), `ManageRoles`, `ViewOperator`,
`ManageOperator`, and the operator-level `UseCrossBrandScope` that unlocks
`withoutBrandScope()` (ADR-0010).

## Authorization

Every write is an authorizing Action (ADR-0015, step 5) with Platform's row rules (`Actions/Concerns/ChecksConsoleScope`): brand rows in the console scope, operator-level settings and operator-wide rows for operator users; operator-team roles pass the dispatcher's brand guard for operator users only (R50). The media upload, theme compile/provisioning/export and default-role provisioning are services (`Media\`, `Theming\`, `Permissions\`), not Actions. Public reads run as `platform:public` (`platform:caddy-ask` for the TLS probe). Navigation and hub entries carry no permission string: an entry names the Query of its page, or a `visible` rule for an external tool. Console-scope narrowing is fail-closed app-wide: `NarrowsToConsoleScope` (and any Query) returns nothing for a non-system actor whose `ConsoleScope` is unresolved. The app-wide guard walks every module; there is no module list.

Dashboard: the operator zone (operator users only; its cards come from other modules, the system links from the `admin.dashboard` slot) and the shared count-trend card (`Dashboard\CountsPerBucket`, `Data\DashboardCountsCardData`, `CountsTrendCard.vue`) that Identity, Community and Gallery use. Cards register through `DashboardCards`; "needs attention" items through `AttentionRegistry`.

Console search (#677, ADR-0099, D-SRC-01 … 08; the foundation, 0.41.0): `Search\SearchSource` is a module's findable kind of row, shaped like `AttentionProvider` — `module()` (the activation gate), `type()` (the stable row key), `query()` (the Query it reads through) and `results(Actor, SearchRequest)` returning `SearchResult` rows (id, type, translated type label, title, subtitle, console path, optional badge with a `ok`/`warning`/`danger` state, optional snippet, `personal`, `exact`; scalars only). Modules register at boot through `ModuleServiceProvider::registerSearchSources()`. `Search\SearchRegistry` copies `AttentionRegistry`'s guards: it asks a source only when `canQuery()` says yes, only for the brands where the module is on (per brand), and a source that throws loses its group, is reported and marks the answer `incomplete`. `Search\ConsoleSearch` is the one server-side search that `ConsoleSearchController` serves as JSON (`admin.search.results`, the palette) and as the Inertia page `admin/search/Index` (`admin.search.index`): the term is cleaned and capped by `Search\LikeTerm` (moved here from FAQ; escapes `%` and `_`), shorter than two characters runs no source, the reach is `ConsoleScope::brandIds()` and `scope` (`all`/`brand`/`event`) and `types` only narrow it, the routes are throttled per person (`platform-search`, 60 a minute) and `no-store`. The palette's live answer is a `POST /admin/search/results` with the term in a JSON body and the console's normal CSRF handling (`X-XSRF-TOKEN`), so the term of every pause in typing stays out of the ingress access log; the page `GET /admin/search?q=` stays shareable like a list page (D-SRC-02), and its `?q=` is in access logs as list pages' searches are (`http.request` logs no query string). A failing source is reported as `Search\SearchSourceFailure` (type, exception class, SQLSTATE, SQL with placeholders), never the original exception, whose message carries the term (D-SRC-07). When any returned row is `personal`, `Events\ConsoleSearchPerformed` writes one `platform.console-search` audit entry with the counts and the scope, never the term. The shell: `AdminSidebarSearch` keeps filtering the menu with no request and opens the palette on Enter or its button, the row "Search everything for …" tops the filtered menu, and `SearchPalette` (reka Listbox in `ui/dialog`, loaded on first use) is opened from anywhere with `useSearchPalette().open(term?)`. Sources so far: events and venues (Event), accounts (Identity, through `AccountsInScopeQuery`), static pages (`Search\StaticPageSearchSource`: title and slug through `StaticPagesAdminQuery`, linking to the editor, which opens on that Query), competitions and disciplines, programme items, teams, shifts and crew, sponsors, content entries and FAQ questions and categories (each in its module). Support requests (Support), library files (Platform, `Search\MediaSearchSource`: file name through `MediaItemsQuery`, linking to the media list with the search applied), galleries, seating plans and categories, games, servers and sessions, and policies (each in its module).

Search quality (#677, D-SRC-05; Postgres only, no engine): every "contains" compares through `public.konventix_unaccent()` on both sides (an IMMUTABLE wrapper over `unaccent`, created with `pg_trgm` and `unaccent` by `2026_11_05_200000`), which a GIN trigram expression index on the same wrapper serves, so "muller" finds "Müller" and "weiss" "Weiß". `Search\LikeTerm::containsOrKey` / `contains` / `addMatches` build it and `rank()` orders exact, then prefix, then contains, then similar-or-long-text hits ahead of the source's own order (a source that builds its own `where` group calls `addMatches` inside and `rank` once outside). Typos are a second pass: `SearchRegistry` runs a source plain first and, only when it returned nothing (`FUZZY_BELOW`), the term has five characters or more (`FUZZY_MIN_LENGTH`) and `LikeTerm` saw name-like columns (`FUZZY_COLUMNS`: name, title, display name, organisation, billing recipient, speaker; never an id, slug, number, code or e-mail), runs it again with `SearchPass` on, where those columns also match by `word_similarity` (`<%`, served by the trigram index) at `platform.search.word_similarity` (0.5). Long text is full text, not contains: `containsOrKey(..., fullText: [...])` adds a `simple`-configuration vector over `public.konventix_unaccent(left(…, 100000))`, built by `Search\FullText::vector` and repeated literally by the index migrations (a GIN expression index, no stored column), queried with `websearch_to_tsquery` plus the last word, cut to letters and digits, as a `:*` prefix; a term with any other character (`%`, `_`, `@`, a hyphen inside a word) skips full text and is a plain literal contains (`FullText::isWordsOnly`). `Search\Snippet::around` cuts the excerpt in PHP (Markdown and HTML dropped, accent-insensitive, every word must be present; Support passes `markdown: false` and stays flat text). Each search runs in one transaction with `SET LOCAL statement_timeout` (`platform.search.statement_timeout_ms`, 2000) and a savepoint per source pass, so a slow source loses its group (`incomplete`) and never the search; the search as a whole has a budget (`platform.search.total_budget_ms`, 4000): each pass's statement timeout is cut to what is left, fuzzy passes stop at half of it, and once it is spent the remaining sources are skipped and the answer is `incomplete`; a term under three characters is ranked on the plain column (exact, then starts-with, no `unaccent()`), because the CASE runs for every matching row before LIMIT (100,000 orders, "an": 290 ms to 133 ms); PgBouncer's transaction pooling makes a session `SET` unsafe, `SET LOCAL` safe.

## Activation

Kernel module. Always active for every brand and not gateable: its provider sets
`$gateable = false` and its routes carry no `ensure-module` middleware. Platform
is the module that implements switching modules off, so it cannot be switched
off itself. Capabilities within it are permission-gated, which is a different
mechanism from activation.

## Open questions

- ~~Assigning a role to a user touches both a brand role (Platform) and a user
  (Identity). Which module owns that screen and that action, given neither may
  import the other's model?~~ **Decision log Round 6 (D-BATCH):** Platform
  owns the role-assignment screen; users are referenced by ULID, never an
  Identity model import.
- ~~ADR-0003 allows per-brand *and* per-event feature scoping through Pennant.
  Which Pennant scope object is canonical, and does Platform or Event own the
  mapping from a request to that scope?~~ **Decision log Round 6 (D-BATCH):**
  per-event Pennant scoping is deferred — brand remains the only scope object
  at release. Mirrored in Event's SPEC.
- ~~What renders on an existing static page when the module that registered
  one of its block types is deactivated for that brand — a placeholder,
  silent omission, or a publish-time rule that prevents the situation
  arising?~~ **Decision log Round 7 (D-BATCH-7):** silently omitted at
  render, matching the renderer's existing unknown/inactive-type behavior;
  the page editor shows a warning badge.
- ~~A brand with several domains needs a canonical one for URL generation,
  mail links, and redirects. Is canonicality a property of the brand or of
  the environment?~~ **Decision log Round 7 (D-BATCH-7):** canonicality is a
  property of the brand — the `is_primary` domain row already in the schema.
- ~~Do brands inherit token defaults from the operator, or is every brand's
  token set standalone?~~ **Decision log Round 7 (D-BATCH-7):** standalone
  per brand; no operator-level token inheritance.
