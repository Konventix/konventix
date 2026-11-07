# FAQ — Specification

> Stable document. Describes what this module *is*. Task tracking lives in
> `TODO.md`. Design: docs/superpowers/specs/2026-10-15-faq-module-design.md.

## Purpose

FAQ keeps a brand's help page: categories and questions with Markdown
answers, a search over them, a hint on the support form, and an import
through the token API (the Eventula help pages).

## Owns

- **`faq_categories` and `faq_entries`** — per brand, ordered by `position`
  (then id), draft or published; entries are `public` or `members`.
- **The Actions** (all audited with `FaqContentChanged`, all bump the page
  cache): `CreateFaqCategory`, `UpdateFaqCategory`, `DeleteFaqCategory`,
  `CreateFaqEntry`, `UpdateFaqEntry`, `DeleteFaqEntry`, the two reorder
  Actions (whole list, `ReordersFaqRows`) and the token API upserts
  `UpsertFaqCategory` / `UpsertFaqEntry` (by `reference`, dry-run safe,
  images in the request).
- **`FaqMarkdown`** (safe CommonMark configuration plus the `media:<ulid>`
  rewrite) and `FaqMediaUsages` (usage records so a referenced image cannot
  be deleted).
- **The public help page** (`/help`, search `?q=`, legacy redirects) and the
  console pages maintaining it (`admin/faq`).
- **The slot contribution** `support.form.before` (the "have you looked at the
  help?" hint), filled only when the visitor may see at least one entry.
- **The token API routes** `GET|POST /v1/brands/{brand}/faq/categories` and
  `/entries` (permission `faq.manage-entries` via the token's role). Since
  #750 also, by id and through the console's own Actions, `PUT`/`DELETE`
  `categories/{category}` and `entries/{entry}`, `POST ...:publish` and
  `:unpublish` on both, and `PUT categories/order` and
  `categories/{category}/entries/order`. Every FAQ Action is `DryRunSafe`
  (audit and the help-page cache bump run after commit) and the audit entry
  names the token.

## Does not own

- Media storage, the media library and the usage registry — Platform
  (`admin.media.quick-store`, `MediaLibrary`); uploading needs
  `platform.manage-media`, which "FAQ-Redaktion" does not carry.
- The support form and the slot mechanism (`/support/form-slots`) — Support;
  Support does not know FAQ exists.
- The audit trail — Compliance.
- The footer link or menu entry to `/help` — Platform (brand footer links);
  nothing adds it automatically.

## Public contract (events)

None.

## Consumes

- Platform: `MediaLibrary`, `AuditableEvent`, `GuestPageCache`, the token API
  plumbing (`ResolveApiBrand`, `ListEnvelope`, external references).
- Support: the slot `support.form.before`.

## Capabilities

Declared in `src/Enums/Permission.php`: `faq.manage-entries` (create, edit,
order, publish, delete). Default role: `faq.editor` ("FAQ-Redaktion"),
brand-scoped. Brand Admins have it too.

**Authorization is ADR-0015 (spec 2026-10-05 Part D).** Writes are authorizing Actions reached through `ActionDispatcher`; the console and token-API reads are `Query` classes under `Queries/`. Public reads by a signed-out visitor run as the existing system actor `faq:public`. The app-wide guard (`tests/Unit/ArchitectureTest.php`) walks every module, this one included; there is no module list.

## Activation

Pennant feature `faq`, gateable per brand (`Brand > Modules`). Off: `/help`,
`/faq` and the console pages answer 404, there is no hint on the support form.

## Decisions

| ID | Decision |
|---|---|
| D-FAQ-01 | Q&A, not articles: categories hold entries, an entry is a question with a Markdown answer; no page blocks, no per-entry pages. |
| D-FAQ-02 | Gated per brand (Pennant). Inactive brand: `/help` and `/faq` answer 404, the support-form hint is absent. |
| D-FAQ-03 | Paths: `/help` is the page; `/faq` and `/help/{category}` redirect 301 to `/help` and `/help#{category}`. Anchors are the category and entry slugs, unique per brand across both tables. The console generates a numeric suffix for a generated slug and refuses a typed clash; the importer refuses a clash (422, no suffix) so `/help#{nice_name}` keeps working. |
| D-FAQ-04 | Visibility: category published or draft; entry published or draft and `public` or `members`. Drafts and members entries are not rendered, not searchable and not in the HTML for a guest. A category without a visible entry is hidden. |
| D-FAQ-05 | Markdown through the module's own `FaqMarkdown` (`html_input: strip`, no unsafe links, tables); Compliance's renderer stays untouched. |
| D-FAQ-06 | Images come from the brand media library: the editor uploads via `admin.media.quick-store` and inserts `![alt](media:<ulid>)`; the renderer rewrites it to the current public URL; usage is recorded; unknown or foreign ids render as alt text. Of the other image sources only `https:` stays; `data:`, `http:` and relative images render as their (escaped) alt text. Deleting a category announces one `entry deleted` per entry before the `category deleted`; creating or moving an entry locks the category row, a vanished category is a 422 on `categoryId`. |
| D-FAQ-07 | Search on `/help?q=`: Postgres `ILIKE` with an escaped, capped term over question and answer of visible entries; client-side filtering of the loaded list for instant typing; no tsvector. |
| D-FAQ-08 | Order by `position`, edited with up/down buttons and saved as a whole list; no drag-and-drop. |
| D-FAQ-09 | Permission `faq.manage-entries`, default role `faq.editor` ("FAQ-Redaktion"). |
| D-FAQ-10 | Console entry "Hilfe/FAQ" in the admin area; no automatic public topbar entry, the operator adds a footer or menu link. |
| D-FAQ-11 | Support hint through the slot `support.form.before` when the visitor may see at least one entry. |
| D-FAQ-12 | Entries are single-language; UI strings via the module catalog `lang/de.json`, English keys. |
| D-FAQ-13 | Migration through the token API, idempotent by `reference` (`eventula:help-category:<id>`, `eventula:help-entry:<id>`), dry-run safe, staging first; HTML to Markdown with pandoc, reviewed by a person; embedded base64 images extracted and uploaded as media. |
| D-FAQ-14 | Out of scope: "FAQ excerpt" page block, relation to events, several languages per entry, entry feedback, versioning of answers. |

## Visibility

What a visitor receives on `/help`, in the search and in the support hint
(one rule, `VisibleFaqEntries`):

| Category | Entry | Entry visibility | Guest | Signed-in brand member |
|---|---|---|---|---|
| published | published | public | shown | shown |
| published | published | members | not rendered, not searchable, not in the HTML | shown |
| published | draft | any | hidden | hidden |
| draft | any | any | hidden | hidden |
| published, no visible entry for this visitor | - | - | category hidden | category hidden |

The console shows everything to holders of `faq.manage-entries`.

## Legacy Eventula links

Checked 2026-10-15 against `src/app/Http/routes.php` of Lan2Play/eventula-manager (`main`;
the project has no `routes/web.php`): the only public help route is `GET /help`
(`HelpController@index`), one page listing every category's entries. There is no
category URL and no entry URL; an entry is `<div id="{nice_name}">` on that page, so
`/help#{nice_name}` keeps working because the importer uses `nice_name` as the slug.
`/help` is therefore the same URL. `/faq` and `/help/{category}` (the rollout checklist's
`/help/faq`) answer 301 to `/help` and `/help#{category}`; there is no
`/help/{category}/{entry}` route because Eventula never had one.

## Cache

The guest page is cached under `guest-page-cache:scope=faq`. Every write
(Action, import) bumps the scope, so a published edit is on `/help` for guests
at once. A request with a session cookie is never stored; `/help?q=` bypasses
the cache because `q` is not an allowed cache query parameter.

Console search (#677, ADR-0099, D-SRC-09): `Search\FaqEntrySearchSource` (question) and `FaqCategorySearchSource` (category name) read through the editors' Queries (`manage-entries`) and link to their edit pages; answers wait for the full-text slice.

## Open questions

None.
