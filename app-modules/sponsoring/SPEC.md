# Sponsoring — Specification

> Stable document. Describes what this module *is*. Task tracking lives in
> `TODO.md`. Design: `docs/superpowers/specs/2026-09-30-event-sponsors-design.md`.

## Purpose

Sponsoring keeps the sponsors a brand presents and shows them where the
brand's visitors and participants look: on an event's public page, on the
live hub while an event runs, and in two page-builder blocks. It starts thin
on purpose: a sponsor, an event's ordered pick of sponsors, and one
visibility rule. Tiers, weights and placement rules are later work (#46).

## Owns

- **Sponsor** (`sponsors`) — a brand's sponsor: name, website (http/https),
  a light logo and an optional dark one (media-library ULIDs, landscape,
  raster), a Markdown description in the brand's language, `active`.
- **Event selection** (`event_sponsors`) — an event's ordered pick of its
  brand's sponsors. `event_id` is Event's ULID as a scalar.
- **Event read model** (`sponsoring_event_summaries`) — name, zone, start and
  end of every event of the brand, projected from Event's contract events.
- **The visibility rule** — a sponsor is shown for an event while it is
  active or once that event has ended; a page block has no event and shows
  active sponsors only (`Support\VisibleSponsors`, D-SPO-04). A competition's sponsors and a prize's sponsor follow the same rule for the competition's event (`forCompetitions()`, `amongForEvent()`).
- **The delete guard** — a sponsor cannot be deleted while it is in use: no event's or competition's selection, no prize (via Platform's `SponsorUsage`), no page block.
- **Competition selection** (`competition_sponsors`, 0.23.4) — a competition's ordered pick of its brand's sponsors, `SyncCompetitionSponsors`, Competition › Sponsors (`/admin/competitions/{competition}/sponsors`, `sponsoring.select-event-sponsors`).
- **Competition read model** (`sponsoring_competition_summaries`) — brand, event, name and status of every competition, drafts included, projected from Competition's contract events.
- **Platform's `SponsorDisplay`** — `Support\SponsoringSponsorDisplay`, bound over Platform's `NoSponsorDisplay`: choices for a prize form and display data for other modules, nothing where the module is off for the brand.
- **Two block types** registered with Platform's block registry: `sponsors`
  (a picked, ordered list; heading; small or large logos) and `sponsor-hero`
  (one sponsor; optional headline and text, falling back to its name and
  description).
- **A live-hub card** (`sponsoring.sponsors`) and an **`event.landing.after`
  contribution** (`sponsoring/EventSponsorsSection`), the slot region rendered
  after the event's Days and Venues (not `event.landing`).

## Does not own

- **Logo files** — Platform's media library (ADR-0035). Sponsoring stores
  ULIDs, records a usage per logo so the library refuses to delete it, and
  asks the library for URLs and dimensions.
- **Pages, their storage and rendering** — Platform. Which pages still show a
  sponsor is Platform's answer (`Blocks\BlockReferences`).
- **The hub layout** — Platform and Event: the operator shows, hides and
  orders the Sponsors card per event in the existing hub layout editor.
- **The money** — quotes, invoices and payments for a sponsorship deal are
  Commerce's (ADR-0006).
- **Booth and exhibition space** — Resources. **Exhibitor registrations,
  crew badges, voucher admissions** — Registration and Admission.
- **Prizes** — Competition's (`competition_prizes`); a prize naming a sponsor is counted through Platform's `SponsorUsage` and blocks deletion (D-CSP-08).
- **Articles about a sponsor** — Content. **Sponsor mentions in mailings** —
  Newsletter and Messaging.

## Public contract (events)

| Event | Emitted when | Payload |
|---|---|---|
| None | | |

No other module has a reason to react to a sponsor yet.

## Consumes

| Event | Owning module | Why |
|---|---|---|
| `EventCreated`, `EventDetailsUpdated`, `EventRescheduled` | Event | `sponsoring_event_summaries`: the console page's header, the brand an event's selection must stay in, and the end D-SPO-04 decides on. Not gated; backfilled by `event:replay-details`. |
| `CompetitionCreated`, `CompetitionAnnounced`, `CompetitionDetailsChanged`, `CompetitionPublished`, `CompetitionUnpublished`, `CompetitionStarted`, `CompetitionFinished`, `CompetitionCancelled` | Competition | `sponsoring_competition_summaries`: the console page's header, the brand a selection must stay in, and the event whose end D-SPO-04 decides on. Not gated; backfilled by `competition:announce-competitions`. |

## Capabilities

Declared in `src/Enums/Permission.php` (ADR-0013):

- `sponsoring.manage-sponsors` — the console's Sponsors list and form.
- `sponsoring.select-event-sponsors` — Event › Sponsors.

Default roles (ADR-0045): **Sponsor Manager** (both, plus `platform.view-media` to pick a logo, #664) and **Event Sponsors**
(`select-event-sponsors`). Brand Admin holds both through `everything`. The
block editors' sponsor list also answers `platform.manage-static-pages`.

- **Token API and MCP tools** (#664, ADR-0073, ADR-0096) under
  `/v1/brands/{brand}/…` (`routes/api/v1/sponsoring.php`): the console over the
  same Query and Actions — sponsors (list, create, replace, delete) under
  `manage-sponsors`, and an event's or a competition's selection (show,
  replace) under `select-event-sponsors`. The finders are `Support\SponsoringRows`
  (shared with the console), the event and the competition come from this
  module's own read models. A selection is saved whole: sponsors not named
  leave it (the sponsor stays), and a body without `sponsorIds` is refused
  rather than read as "clear". A delete the guard refuses (D-SPO-05) is
  `SponsorInUse`: a form error in the console, 409 `in_use` on the API.
  A logo is a media id: picked from Platform's `GET brands/{brand}/media`
  (`platform.view-media`) or uploaded with its `POST brands/{brand}/media`
  (`platform.manage-media`, #736; API only, no MCP tool); there is no fetch
  from a URL, and
  `GuardsSponsorLogos` answers a file of another brand, a non-library file or a
  non-landscape picture as a 422 on the logo field. Every write opts into
  `dryRun`, a `POST` takes an `Idempotency-Key`, and every write leaves a
  `sponsoring.*` audit entry (`sponsor-created`, `sponsor-updated`,
  `sponsor-deleted`, `event-sponsors-saved`, `competition-sponsors-saved`),
  raised after the commit by `SponsoringActionRecorded`, from the console too.

**Authorization is ADR-0015 throughout (spec 2026-10-05 Part D).** Every write
is an `AuthorizingAction` (with a row rule: the console scope plus the module
switched on for the brand) reached through `ActionDispatcher`; every console
read is a `Query`; Sponsoring's console controllers never call `Gate::authorize`
and never query a model. The public surfaces (hub card, page blocks, event
landing) read through `Support\VisibleSponsors`, the one visibility rule
(D-SPO-04). An architecture test in `tests/` enforces it. The remaining modules are listed in #427.

## Activation

Pennant feature `module:sponsoring`. With it off for a brand: the console's
Sponsors list and Event › Sponsors answer 404 for that brand, the event
dashboard shows no Sponsors button, the hub card, the landing section and
both blocks do not render (existing slot, hub and block gates), and the
editor does not offer the blocks. Stored sponsors, selections and block
payloads stay; the event read model keeps projecting, so switching the
module on later needs no backfill.

With the module off: Competition › Sponsors answers 404, the competition editor shows no Sponsors link, competition pages, the overview, the hub card and the block show no sponsor, and the prize form offers none.

Console search (#677, ADR-0099, D-SRC-09): `Search\SponsorSearchSource` finds sponsors by name through `SponsorsQuery` (`manage-sponsors`) and links to the edit page; a sponsor has no event, so a picked event leaves it unchanged.

## Open questions

- Tiers and weights, and whether a tier changes where a sponsor appears
  (#46).
- Whether an event concluded early by hand should count as ended for
  D-SPO-04 (today: only its scheduled end counts; the read model has no
  state).
- Whether a sponsor is ever linked to a Commerce customer/invoice recipient.
- Sponsor self-service accounts (would pull Identity and capabilities in).
