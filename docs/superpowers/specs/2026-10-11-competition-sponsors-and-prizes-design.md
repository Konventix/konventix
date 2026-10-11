# Competition Sponsors and Prizes — design

Date: 2026-10-11 · Modules: `app-modules/competition` (prizes), `app-modules/sponsoring` (competition sponsors), `app-modules/platform` (lookup contract) · Builds on: [Event Sponsors](2026-09-30-event-sponsors-design.md) (0.14.0) · ADR-0004 (module boundaries), ADR-0015 (Actions/Queries), ADR-0035 (media library)

## 1. Goal

Organisers show who backs a competition and what can be won there. A sponsor of the brand can be featured on one or several competitions, and a competition lists prizes ("1. Platz — 50 € Gutschein, provided by X"). Everything is presentation only: nothing decides, records or announces who wins a prize.

## 2. Decisions

| ID | Decision |
|---|---|
| D-CSP-01 | **Split ownership.** Prizes belong to Competition, so they work when the brand has Sponsoring switched off. The competition ↔ sponsor selection belongs to Sponsoring, built like `event_sponsors`. |
| D-CSP-02 | **Prize shape.** Free placement label (required, ≤ 60, e.g. "1. Platz", "Platz 2–4", "Bester Headshot"), prize text (required, ≤ 160, e.g. "50 € Gutschein"), optional description (plain text, ≤ 500), optional picture from the media library, optional sponsor. Manual order (up/down), stored as `position`. |
| D-CSP-03 | **No logic.** No winner assignment, no amounts, no link to Commerce coupons, no notifications. A prize text may *say* "50 € coupon". |
| D-CSP-04 | **Lookup contract.** Competition never reads Sponsoring tables. Platform defines a small contract (working name `SponsorDisplay`) that Sponsoring implements: display data (id, name, url, light/dark logo URLs) for given sponsor ids in the context of an event, and the ordered visible sponsors of a competition. Without Sponsoring active for the brand, the bound fallback returns nothing. |
| D-CSP-05 | **Visibility.** Prizes appear only on a *published* competition. Sponsors follow D-SPO-04 unchanged: shown if active **or** the competition's event has ended. A prize whose sponsor is hidden still shows, without the sponsor. |
| D-CSP-06 | **Permissions.** Prizes: existing `competition.manage-competitions`. Competition sponsors: existing `sponsoring.select-event-sponsors` (same orga people as event sponsors; no new permission, no role chore). |
| D-CSP-07 | **Editable at any time**, including after publication and after the competition finished — nothing depends on it. |
| D-CSP-08 | **Delete guard.** A sponsor referenced by a competition selection or by a prize cannot be deleted (extends D-SPO-05); the console offers deactivation. Prize references reach Sponsoring through a reference counter Competition registers on Platform (same direction as the block-reference guard), not by Sponsoring reading Competition tables. |
| D-CSP-09 | **Surfaces:** competition page, tournament overview of the event, live hub card "Prizes", page-builder block "Competition prizes". The Competition Board projection is out of scope. |

## 3. Data

**Competition**
- `competition_prizes`: `id` ULID, `brand_id`, `competition_id` (FK `competitions`, cascade), `position` int, `placement` string(60), `prize` string(160), `description` string(500) nullable, `image_media_id` (ULID scalar, nullable — no FK onto Platform's table per ADR-0014; the file is protected by the usage recorded via `MediaLibrary::recordUsage/releaseUsage`), `sponsor_id` ULID scalar nullable (no FK — Sponsoring's table), timestamps. Index `(competition_id, position)`.

**Sponsoring**
- `competition_sponsors`: `id` ULID, `brand_id`, `competition_id` ULID scalar, `sponsor_id` (FK `sponsors`), `position` int, unique `(competition_id, sponsor_id)`, index on `sponsor_id`.
- `sponsoring_competition_summaries`: Sponsoring's read model of competitions — `id`, `brand_id`, `event_id`, `name`, `status`. Fed by Competition's existing contract events (`CompetitionAnnounced`, `CompetitionDetailsChanged` incl. an event change, `CompetitionPublished`/`Unpublished`, `CompetitionCancelled`); the plan checks each carries what the summary needs and adds fields additively if not. "Event has ended" comes from the existing `sponsoring_event_summaries`. A backfill command follows the `event:replay-details` pattern (operations note).
- Competitions are never deleted (cancelled instead); a cancelled competition keeps its selection and prizes, and its public page shows them as today's page shows a cancelled competition.

## 4. Console

- **Competition › Prizes** — a section on the competition edit page (`admin/competitions/Edit.vue`): ordered list with up/down, add, edit, remove; form fields per D-CSP-02; picture via `MediaPicker`; sponsor dropdown fed by the lookup contract with the competition's brand (hidden when Sponsoring is off for the brand). One save, `useForm` + `useUnsavedChanges` (ADR-0038). Actions per ADR-0015 (`SavePrizes` or per-row Actions — plan decides), brand-checked, audited like sibling competition console Actions.
- **Competition › Sponsors** — `/admin/competitions/{competition}/sponsors`, owned by Sponsoring, a copy of the event sponsors page (selected list with order, brand's other sponsors with "Add", inactive badge). Linked from the competition editor through a console slot Sponsoring registers (no Competition → Sponsoring import).

## 5. Public surfaces

All logos render through the existing `SponsorLogo` component (light/dark, SSR-safe, server-resolved URLs). Every surface renders nothing when it has nothing to show.

- **Competition page** (`competition/Competition.vue`): section "Prizes" — cards in manual order: placement badge, prize text, description, picture if set, "provided by" + sponsor logo/link if visible. Below it a "Sponsored by" logo row of the competition's visible sponsors.
- **Tournament overview** (`competition/EventTournaments.vue`): per competition card a "presented by" logo row (at most 3 logos, then "+N") and a "Prizes" hint when the competition has prizes.
- **Live hub card "Prizes"** (Competition, new `HubCard`, toggled and positioned in the existing hub layout editor): the active event's published competitions with prizes — name, compact prize list (placement, prize, small sponsor logo), link to the competition page; withdrawn when none.
- **Page-builder block "Competition prizes"** (Competition): editor picks one competition of the brand, optional heading, switch "show competition sponsors"; renders the same cards and logo row as the competition page; an unpublished competition renders nothing and the editor shows a hint.

Copy: English keys in the module catalogs, German du-form (`lang/de.json`).

## 6. Boundaries

- Competition uses Platform contracts only: lookup contract (D-CSP-04), media library, hub registry, block registry, reference-counter registry (D-CSP-08), permissions, `ConsoleScope`.
- Sponsoring uses Platform contracts and Competition's public events only; its read model is its own table.
- The ADR-0004 architecture test stays green; module gates already keep a switched-off module's blocks, cards and slots from rendering.

## 7. Tests

- Prizes: create, edit, reorder, remove; validation (lengths, foreign-brand sponsor, foreign-brand picture); permission `manage-competitions`; audit.
- Competition sponsors: selection + order persistence; foreign-brand sponsor refused; permission `select-event-sponsors`; read model fed by each competition event; backfill command.
- Visibility: unpublished competition hides prizes everywhere; inactive sponsor hidden before, shown after the event's end; hidden sponsor leaves its prize card without sponsor; Sponsoring off → prizes without sponsors; Competition off → nothing.
- Lookup contract with Sponsoring on and off (fallback).
- Delete guard: sponsor referenced by a competition selection; by a prize.
- Hub card payload and withdrawal when empty; tournament overview props; block `resolve()` and editor validation.
- DryRun walk of the new console pages; ADR-0004 architecture test.

## 8. Docs

Update `app-modules/sponsoring/SPEC.md` and `app-modules/competition/SPEC.md`; operations note for the read-model backfill after the first rollout; GitLab issue for the feature linked to #46.

## 9. Out of scope

Winner assignment or any prize logic; prize amounts or Commerce coupon links; notifications about prizes; Competition Board projection; multilingual prize texts; prize-only sponsors that are not in the brand's sponsor list; sponsor tiers (#46).
