# Event Sponsors — design

Date: 2026-09-30 · Release: 0.14.0 · Module: `app-modules/sponsoring` (existing empty, gateable scaffold) · Related: #46 (tiers and public presentation, stays open for tiers/weights)

## 1. Goal

The operator (and brand admins) keep a brand's sponsors in the console. Each event picks sponsors from its brand in a chosen order. Sponsors appear on the live hub, on the public event page and in two page-builder blocks. Tiers, weights and placement rules come later and are out of scope.

## 2. Decisions

| ID | Decision |
|---|---|
| D-SPO-01 | Sponsors belong to a brand (`BelongsToBrand`, ULID). Fields: display name, link (http/https only), light logo (required), dark logo (optional; missing → light logo in both themes, as the brand logo), description (Markdown, one language), `active`. |
| D-SPO-02 | Logos come from the Platform media library (ADR-0035) via `MediaPicker`; no own upload. Raster only (the library rejects SVG). A logo must be landscape (width > height), checked on save against the stored image's dimensions. |
| D-SPO-03 | Each event has an ordered sponsor selection (manual order, up/down). Sponsoring stores the event id as a scalar; no Event model import (ADR-0004). |
| D-SPO-04 | Visibility, one rule for every surface: a sponsor is shown for an event if it is active **or** that event has ended. Blocks have no event, so they show active sponsors only. |
| D-SPO-05 | A sponsor can be deleted only while no event selection and no page block references it; otherwise the console offers deactivation. |
| D-SPO-06 | Surfaces: Live hub card `sponsoring.sponsors` (toggled and positioned in the existing per-event hub layout), public event page section (slot `event.landing`), page-builder blocks "Sponsors" (multi) and "Sponsor Hero" (single). |
| D-SPO-07 | Sponsor Hero: optional block headline and optional block text; empty block text falls back to the sponsor's description. Logo, name and "Visit website" come from the sponsor. |
| D-SPO-08 | Permissions (ADR-0013 enum + `permissions:sync`): `sponsoring.manage-sponsors` (Brand Admin by default), `sponsoring.select-event-sponsors` (event orga roles by default, per ADR-0045). |
| D-SPO-09 | Links open in a new tab with `rel="noopener noreferrer"`; the logo is the link, the sponsor name its alt text. |

## 3. Data

- `sponsors`: `id` ULID, `brand_id`, `name` (≤ 120), `url` (≤ 2048, http/https), `logo_media_id` (FK `media_items`, required), `logo_dark_media_id` (FK, nullable), `description` (text, nullable, Markdown), `active` (bool, default true), timestamps. Media FKs `restrictOnDelete`, and usage recorded through `MediaLibrary::recordUsage/releaseUsage` (pattern of `UpdateBrand`), so a used logo cannot be deleted from the library.
- `event_sponsors`: `id` ULID, `brand_id`, `event_id` (ULID scalar), `sponsor_id` (FK `sponsors`, cascade on delete is never reached because of D-SPO-05), `position` (int), unique `(event_id, sponsor_id)`.
- `sponsoring_event_summaries`: the module's own read model of events (id, brand_id, name, starts_at, ends_at, timezone), fed by the Event module's lifecycle events exactly as Admission's and Competition's `EventSummary` models are; used for the brand check on selection, "has ended" (D-SPO-04) and the console page header. A replay command follows the existing `event:replay-details` backfill.
- Block references: the "Sponsors" block stores `sponsorIds: list<ULID>` (ordered), "Sponsor Hero" stores `sponsorId`. Deletion guard (D-SPO-05) asks Platform which stored block compositions reference a sponsor id under the two block keys; if Platform has no such query yet, the plan adds one to Platform's block layer (no Sponsoring access to Platform tables).

## 4. Console

- **Sponsors** (admin nav, gated by module activation and `manage-sponsors`): list of the selected brand's sponsors (logo thumbnail, name, link, active badge, "used by N events"), create/edit form (name, link, `MediaPicker` light + dark, Markdown description with preview, active switch), logo preview on light and on dark background. Brand users only reach their brand (#163 `ConsoleScope`); the operator picks the brand as elsewhere.
- **Event › Sponsors** (`/admin/events/{event}/sponsors`, `select-event-sponsors`): linked from the event dashboard through slot `event.admin.dashboard`. Selected list with up/down and remove; below it the brand's other sponsors with "Add"; inactive sponsors carry a muted badge "hidden while the event has not ended". One save for selection and order; `useForm` + `useUnsavedChanges` (ADR-0038).
- **Live hub**: no new console UI; the card appears in the existing hub layout editor.

## 5. Public surfaces

A shared `SponsorLogo` component renders the light/dark pair with CSS (`dark:hidden` / `hidden dark:block`, as `AppLogo.vue`), SSR-safe, URLs resolved server-side. Logos keep their aspect ratio at a fixed height.

- **Hub card** — event order, logo height ≤ 48 px (phone) / 64 px (desktop), hidden when no sponsor is visible.
- **Event page** (`event.landing` slot, props resolved server-side by closure) — section "Sponsors" below the event details, larger logos with the name underneath, hidden when empty.
- **Block "Sponsors"** — editor: pick and order sponsors from the brand, optional heading, logo size small/large; renders nothing when no picked sponsor is active (editor shows a hint).
- **Block "Sponsor Hero"** — editor: one sponsor, optional headline, optional text; page: large logo beside headline + text (or description), "Visit website" button; stacks on phones; an inactive sponsor hides the block.

## 6. Boundaries

Sponsoring uses only Platform contracts: media library, block registry, hub registry, slot registry, navigation, permissions, `ConsoleScope`, and its own event read model fed by events. The ADR-0004 arch test must stay green. Blocks and slots of a module that is off for the brand do not render (existing gates).

## 7. Tests

Visibility rule (active; inactive + ended event; inactive + running event; blocks ignore events); brand isolation (foreign sponsor on event, in a block, foreign logo media); permissions on both console pages; selection + order persistence; delete guard (event reference, block reference); landscape and URL validation; hub card payload and hidden-when-empty; event landing slot props; both blocks' `resolve()` and editor validation; DryRun walk of new console pages; module off → nothing renders.

## 8. Docs

Fill `app-modules/sponsoring/SPEC.md` and `TODO.md`; new GitLab issue "Event sponsors" in 0.14.0 linked to #46; operations note for the read-model backfill after the first rollout.

## 9. Out of scope

Tiers, weights, placement rules, rotation/randomness, click statistics, sponsor self-service accounts, sponsor tickets (#113), SVG logos, multilingual descriptions.
