# FAQ Module — design

Date: 2026-10-15 · Issue: #461 · Release: 0.25.0 · Modules: new `app-modules/faq` (Konventix\Faq), `app-modules/platform` (media library, blocks not used), `app-modules/support` (hint on the form), `contrib/eventula-migration` (import step) · Builds on: ADR-0003 (Pennant module gate), ADR-0004 (module boundaries), ADR-0015 (Actions/Queries), ADR-0035 (media library), ADR-0068 (i18n), the Eventula migration design of 2026-09-22

## 1. Goal

Each brand gets a help page with questions and answers that the orga maintains in the console. sxlan.de/help shows the migrated Eventula FAQ again (404 since the move on 2026-10-14; the SX31 description and old links point to it), and single answers can be linked.

## 2. Decisions

| ID | Decision |
|---|---|
| D-FAQ-01 | **Q&A, not articles.** Categories hold entries; an entry is a question with a Markdown answer. No page blocks inside entries, no per-entry pages. |
| D-FAQ-02 | **Gated per brand** (Pennant, `$gateable = true`). Inactive brand: `/help` and `/faq` answer 404, the support-form hint is absent. |
| D-FAQ-03 | **Paths.** `/help` is the page; `/faq` → 301 `/help`; Eventula's `/help/{categorySlug}` → 301 `/help#{categorySlug}`; `/help/{categorySlug}/{entrySlug}` (if Eventula had it) → 301 `/help#{entrySlug}`. Anchors: category slug and entry slug, unique per brand across both (entries get a numeric suffix on clash). |
| D-FAQ-04 | **Visibility.** Category: published or draft. Entry: published or draft, and `public` or `members` (logged-in brand members). A draft or a members entry for a guest is not rendered, not searchable and not in the HTML. A category with no visible entry is hidden. |
| D-FAQ-05 | **Markdown** rendered like legal texts (`PolicyMarkdown`'s safe configuration: `html_input: strip`, `allow_unsafe_links: false`, tables). The FAQ module holds its own `FaqMarkdown` with that configuration plus the `media:` rewrite (D-FAQ-06); Compliance's class stays untouched (ADR-0004). |
| D-FAQ-06 | **Images in answers** come from the brand media library. The console editor's image button uploads via the existing `admin.media.quick-store` and inserts `![alt](media:<ulid>)`; the renderer rewrites `media:<ulid>` to the item's current public URL (survives disk moves). Usage is recorded with `MediaLibrary::recordUsage`/`releaseUsage` so a referenced image cannot be deleted. Unknown/foreign ULIDs render as plain alt text. |
| D-FAQ-07 | **Search** on `/help?q=`: Postgres `ILIKE` with escaped term over question and answer of visible entries (pattern of `AttendeeListQuery::escapeLike`). Client-side filtering of the already loaded list is used for instant typing; the server query serves the no-JS/SSR case and deep links. Fine for hundreds of entries; no tsvector. |
| D-FAQ-08 | **Order** by `position` (categories; entries within a category), edited with up/down buttons (sponsoring `order.ts` pattern), saved as a whole list. No drag-and-drop dependency. |
| D-FAQ-09 | **Permissions.** `faq.manage-entries` (create, edit, order, publish, delete); default role `faq.editor` ("FAQ-Redaktion") via `defaultRoles()`. Brand-scoped like other content permissions. |
| D-FAQ-10 | **Navigation.** Console: "Hilfe/FAQ" under the brand content area (`AREA_ADMIN`, permission `faq.manage-entries`). Public: no automatic topbar entry; the operator adds a footer or menu link (existing `FooterLinks` / brand menu). |
| D-FAQ-11 | **Support hint.** When the module is active and has at least one visible entry, the support form shows "Hast du schon in der Hilfe nachgesehen?" linking to `/help`. Wired as a UI slot Support offers (`support.form.before`), filled by the FAQ module; Support does not know FAQ exists (ADR-0004). |
| D-FAQ-12 | **Language.** Entries are single-language (German content on sxlan.de). UI strings via the module catalog `lang/de.json`, English keys. |
| D-FAQ-13 | **Migration** through the token API like every other Eventula step: idempotent by `reference` (`eventula:help-category:<id>`, `eventula:help-entry:<id>`), dry-run safe, run on staging first. HTML → Markdown with pandoc (`gfm-raw_html`), reviewed by a human before publishing. Embedded base64 images are extracted to files and uploaded as media. |
| D-FAQ-14 | **Out of scope:** "FAQ excerpt" page block, relation to events, multiple languages per entry, entry feedback ("war das hilfreich?"), versioning of answers. |

## 3. Data

- `faq_categories`: `id` ULID, `brand_id` (`BelongsToBrand`), `title` string(120), `slug` string(140), `description` string(500) nullable, `position` int, `published_at` nullable, `reference` string(120) nullable, timestamps. Unique `(brand_id, slug)`, unique `(brand_id, reference)`.
- `faq_entries`: `id` ULID, `brand_id`, `category_id` (FK cascade), `question` string(300), `slug` string(160), `answer` text (Markdown, ≤ 20 000), `visibility` string (`public`|`members`), `position` int, `published_at` nullable, `reference` string(120) nullable, timestamps. Unique `(brand_id, slug)`, unique `(brand_id, reference)`, index `(category_id, position)`.
- Slug uniqueness across categories and entries (D-FAQ-03) is enforced by the Actions (one query over both tables), not by a constraint.
- Media usage rows via `MediaLibrary` keyed by the entry id, re-synced on every save from the `media:` references in the answer.

## 4. Public page

- `GET /help` (`web`, `ensure-module:faq`, `guest-page-cache` for guests) → Inertia `faq/Index`: categories in order, each with its entries as an accordion (`<details>`-style, keyboard and screen-reader friendly; open entry follows the URL hash), search field on top, empty state. SSR renders all visible answers so the anchors work without JS.
- Opening `/help#entry-slug` expands and scrolls to that entry; each entry has a "Link kopieren" action.
- Page title "Hilfe", meta description from the brand.

## 5. Console

- `/admin/faq` (brand picker as in other brand-content screens): list of categories with entry counts, up/down, publish switch, edit, delete (only when empty — or with confirmation that deletes its entries).
- Category edit: title, slug (generated, editable), description, published.
- Entries per category: list with up/down, visibility badge, published switch; edit form with question, slug, answer (Markdown textarea with preview tab and image button, D-FAQ-06), visibility, published; move to another category.
- Actions: `CreateFaqCategory`, `UpdateFaqCategory`, `DeleteFaqCategory`, `ReorderFaqCategories`, `CreateFaqEntry`, `UpdateFaqEntry`, `DeleteFaqEntry`, `ReorderFaqEntries`, publishing as a `published` flag on the update Actions. All dispatched through `ActionDispatcher`, all audited (create/update/delete/publish).

## 6. Token API (migration)

- `POST /v1/faq/categories` — upsert by `reference`: title, slug, description, position, published.
- `POST /v1/faq/entries` — upsert by `reference`: categoryReference, question, slug, answer (Markdown), visibility, position, published, `images[]` `{name, contentBase64, alt}`. The server stores each image via `StoreMediaUpload` (idempotent by `reference` + image name), rewrites `![…](image:<name>)` placeholders in the answer to `media:<ulid>`, then saves.
- Both `dryRunSafe`, brand from the token, permission `faq.manage-entries`.
- `contrib/eventula-migration`: `extract-help.py` (from the throwaway MySQL: `help_category`, `help_category_entrys`; Eventula's `status` maps to published), base64 `<img>` → files + `image:` placeholders, pandoc conversion, output for review in the work dir; `to_api.py` payload builders with pytest cases; `run-migration.sh --step help` with `--texts-reviewed`-style gate; verify script compares counts and slugs. Old Eventula URL shapes are confirmed against the Eventula route file before the redirects are finalised.

## 7. Tests

- `FaqPublicPageTest`: inactive brand 404; order; drafts and members entries hidden from guests, members entries shown to members; search hits question and answer, escapes `%`/`_`; `/faq` and legacy redirects; SSR contains anchors.
- `FaqAdminTest`: gate 403; CRUD; reorder; slug uniqueness across categories and entries; delete rules; audit rows.
- `FaqMarkdownTest`: stripped HTML, unsafe links, `media:` rewrite, foreign/unknown media id, usage recorded and released.
- `FaqApiTest`: upsert idempotent by reference; images stored once; dry run writes nothing; permission.
- `SupportFormHintTest`: hint present only with active module and a visible entry.
- Vitest: accordion opens from hash; order helpers reuse.
- pytest: extract/convert of a fixture with a base64 image; payload shape.

## 8. Rollout

1. Release with 0.25.0; enable "FAQ" for SXLAN on staging, run the help step against staging, review the converted texts (directions with images), fix by hand where pandoc output is poor.
2. Same on production; add a footer link "Hilfe" → `/help`; check old links (`/help`, `/help/faq`) from the SX31 description.
