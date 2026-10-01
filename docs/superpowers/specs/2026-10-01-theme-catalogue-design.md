# Theme catalogue, shape and font tokens, browser-rendered themes — design

Date: 2026-10-01 · Includes #313 · Module: Platform (theming lives there, module-map) · Partly supersedes ADR-0008 (new ADR-0074)

## 1. Goal

A brand can look different per event without code changes (#313: "Retro-90s buildable without code patches"). The operator keeps a catalogue of themes every brand can offer; each brand keeps its own theme; logged-in users pick one of the brand's offered themes in their settings; the operator (or a brand admin) can set a brand's default and reset everyone's choice to steer users to a new look. Themes are rendered by the browser from generated, immutable CSS files, so pages stay cacheable and themes are open, plain files.

## 2. Decisions

| ID | Decision |
|---|---|
| D-THM-01 | Theme format `konventix.brand-theme/v3` extends v2 (colour tokens light/dark, overrides, authoringGuide) with **shape tokens** and **font references**. v2 files import unchanged; missing v3 values take today's look as defaults. |
| D-THM-02 | Shape tokens for three element groups — **controls** (buttons, inputs, badges), **surfaces** (cards, panels, tables), **overlays** (dialogs, menus, popovers, tooltips): radius, border width, border style (`solid`/`dashed`/`double`/`none`), shadow (`none` / `soft` / `hard`; hard = offset x/y + colour token). All values from fixed, validated ranges. |
| D-THM-03 | Fonts from an **operator-maintained font list**: WOFF2 uploads via the Platform media library, each with a display name, family name, weights and styles. A theme references a heading font and a body font (or the built-in default). Fonts are served only from Konventix storage, never external services; licensing is the operator's responsibility. |
| D-THM-04 | Two theme owners, one format and one editor: **catalogue themes** (operator, usable by all brands, brands cannot edit them) and the **brand theme** (one per brand, edited by brand admins as today). |
| D-THM-05 | On save, a theme is validated (contrast ≥ 4.5:1 per ADR-0055 pairs, allowed shape values, existing fonts) and compiled to a **static CSS file**: `:root{…}` and `.dark{…}` token blocks plus `@font-face` rules. The file name carries a content hash; it is stored on the media disk and served `Cache-Control: public, max-age=31536000, immutable`. Raw CSS is never accepted. |
| D-THM-06 | **Brand theme settings** (one dialog, operator for any brand, brand admin for own brand): default theme (brand theme or a catalogue theme), the catalogue themes offered, and **"Reset users' theme choices for this brand"**. Reset increments the brand's `theme_generation` and deletes stored user choices for that brand; it is audit-logged. |
| D-THM-07 | **User choice** lives in the user's settings (`/settings/appearance`, next to light/dark/system), logged-in users only; guests always see the brand default. Stored server-side per user and brand together with the generation it was made in; mirrored to browser storage only for a flicker-free start. |
| D-THM-08 | **Browser rendering:** brand pages carry a small JSON of offered themes (id, name, file URL), the default and the generation — identical for all users of a brand — plus, for logged-in users, their stored choice. An inline head script picks the stylesheet (stored choice if still offered and same generation → else default) and inserts exactly one `<link rel="stylesheet">` before first paint; on load error it falls back to the default. Switching in settings swaps the link without reload. |
| D-THM-09 | Light/dark stays independent (`.dark` class, existing appearance switch); every theme file contains both schemes. |
| D-THM-10 | Server-rendered outputs (mails, PDFs/tickets, OG images) keep the brand default theme. The admin console keeps its fixed look and ignores user themes. |
| D-THM-11 | Components use only token-based utilities for radius/shadow/border of their element group; the ESLint guard extends from palette colours to raw `rounded-*` / `shadow-*` / `border-*` width utilities in components. |
| D-THM-12 | CSP allows stylesheets and fonts only from the app origin and the brand's media disk origin (ADR-0043 brand buckets included). |

## 3. Data

- `themes`: `id` ULID, `scope` (`catalogue` | `brand`), `brand_id` (null for catalogue), `name`, `document` (JSON v3), `css_path` + `css_hash` (generated file), `created_by`, timestamps. Exactly one `brand` theme per brand.
- `theme_fonts`: `id` ULID, `display_name`, `family`, `media_id` (WOFF2 in the media library, usage recorded), `weights` (list), `styles` (list), timestamps.
- `brand_theme_settings` (or columns on `brands`): `default_theme_id`, `offered_theme_ids` (ordered list), `theme_generation` (int, default 1).
- `user_theme_choices`: `user_id`, `brand_id`, `theme_id`, `generation`, timestamps; unique (user, brand).
- Migration: each brand's current `theme_tokens`/`theme_tokens_dark` become its v3 brand theme (defaults for new tokens); `default_theme_id` = that theme; offered list empty. A backfill command generates all CSS files; it runs in the deploy (ops note). Old columns stay until a later cleanup.

## 4. Console

- **Operator:** Theme catalogue (list, create, edit, duplicate, import/export v2/v3, delete — refused while any brand offers it or uses it as default), Font list (upload WOFF2, edit metadata, delete — refused while a theme uses the font).
- **Editor** (catalogue and brand themes): Colours (light/dark, contrast check as today), Shape (per element group), Fonts (heading/body from the list), live preview (button, input, card, dialog, text sample, both schemes).
- **Brand theme settings dialog:** default, offered catalogue themes, reset users' choices (with confirmation and a count of affected choices).
- Permissions: existing brand theme capability for brand theme + brand settings; new operator capability for catalogue and fonts (ADR-0013 enum, ADR-0045 defaults).

## 5. Public side

- Every brand page head: theme JSON + inline picker script + one stylesheet link; the old inline `<style id="konventix-brand-tokens">` block is removed.
- `/settings/appearance`: theme selector with preview swatches (colours, corners, shadow, font sample), saved per brand.
- Fallbacks: offered theme removed → default; generation changed → default; file load error → default; no setting at all → the brand theme, which looks exactly like today.

## 6. Components

Buttons, inputs, selects, badges (controls), cards, panels, tables (surfaces), dialogs, sheets, dropdowns, popovers, tooltips (overlays) take radius/border/shadow from their group's tokens via Tailwind `@theme` utilities. Today's values are the defaults, so a brand without a v3 theme sees no change.

## 7. Error handling

Invalid theme input → field errors, nothing saved; CSS generation failure → save rolls back; missing CSS file at render → default theme file; missing font file → the theme falls back to the default font stack (CSS `font-family` fallback list).

## 8. Tests

Validation (contrast, shape ranges, unknown fonts); deterministic file name per content, new name on change; immutable caching headers; delete guards for themes and fonts; offered/default/reset incl. generation increment and deletion of stored choices; user choice per brand and every fallback; brand isolation (a brand admin cannot touch another brand or edit catalogue themes); v2 import; migration of existing brand themes; picker script decision as a pure function (Vitest); CSP header contains the media origin; ESLint guard on raw shape utilities; DryRun walk of new console pages.

## 9. ADR

New ADR-0074 "Themes are browser-rendered from generated, cacheable CSS files": keeps ADR-0008's semantic tokens, contrast refusal and lint guard; replaces server-side token injection; adds catalogue, user choice, shape and font tokens. ADR-0008 marked partly superseded; ADR-0055 references the catalogue contrast check.

## 10. Slices

1. v3 format, CSS generation/serving, ADR-0074, migration + backfill; pages load the brand file instead of the inline block (no visible change).
2. Shape tokens: components on group tokens, ESLint guard, Shape tab.
3. Font list + Fonts tab.
4. Catalogue, brand settings dialog (default, offered, reset with generation).
5. User choice in `/settings/appearance`, picker script, persistence.
6. Docs/ops (backfill command, CSP note), GitLab issue linked to #313.

## 11. Out of scope

Per-event or scheduled themes, raw CSS, layout variants, a themeable admin console, external font services, guest theme choice, a choice shared across brands.
