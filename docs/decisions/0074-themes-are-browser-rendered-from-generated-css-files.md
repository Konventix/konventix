# ADR-0074: Themes are browser-rendered from generated, cacheable CSS files

**Status:** accepted (2026-10-01; design
`docs/superpowers/specs/2026-10-01-theme-catalogue-design.md`, plan
`docs/superpowers/plans/2026-10-01-theme-catalogue.md`) — partially
supersedes ADR-0008: its semantic tokens, contrast refusal and lint guard
stand; its server-side token injection is replaced.

## Context

ADR-0008 gave every brand its own colours: semantic tokens, contrast
refusal, an ESLint guard, and the brand's overrides injected server-side as
an inline `<style>` in the root template. A brand that changes its look
per event — SXLan has run "Retro", "Pixelart", "Halloween" and "Black and
White", and wants "Retro-90s" next (#313) — needs more than colours:
corners, borders, shadows and fonts. The operator also wants themes as
reusable pieces, offered by several brands, and members who may pick one
of the looks a brand offers.

Server-side injection does not stretch that far. A per-member choice makes
the inline block vary per member as well as per brand. Fonts need
`@font-face` rules, and writing those from tenant data into an inline
`<style>` widens exactly the injection surface the root template's
whitelist was built to keep narrow. And a theme that exists only as a
column cannot be cached, handed around or diffed as a file.

## Decision

**A theme is a validated document compiled into a static, content-addressed
CSS file; the browser loads exactly one such file per page.**

1. **One format, two owners.** `konventix.brand-theme/v3` extends v2: the
   colour overrides of both schemes, plus shape tokens for three element
   groups — controls, surfaces, overlays: radius, border width and style,
   shadow `none`/`soft`/`hard` — and a heading and a body font by family.
   v2 and v1 files still import and keep today's look for what they lack.
   The operator keeps a catalogue of themes every brand may offer; every
   brand keeps one brand theme; one editor edits both.
2. **Validated, then compiled.** A save is refused — not warned about —
   when a colour pair falls below 4.5:1 (ADR-0008, ADR-0055), a shape value
   leaves its fixed range, or a font is not on the operator's font list.
   `Theming\ThemeStylesheet` compiles the document into a file that
   declares only what differs from the platform defaults in
   `resources/css/app.css`, under `html:root` / `html:root.dark`. Raw CSS is
   never accepted.
3. **Cacheable files, stored in the database.** The file name is the
   content hash. The compiled stylesheet is stored on the theme's own row
   (`themes.css`, with `css_hash`) — not on the media disk or a bucket —
   and served by the application from its cache (key: theme and hash, so
   never stale), filled from the row; a row without bytes yet is compiled
   on its first request (compiling is deterministic). It is served on every
   brand host, so fonts are same-origin, with `Cache-Control: public,
   max-age=31536000, immutable`. A stale hash is a 404, never other bytes.
   The database is the one server-side store every web pod sees: pods have
   no shared local disk, and a bucket read sat in front of every first
   paint (amended 2026-10-01, operator decision). Fonts are uploads and
   stay on the media disk (point 6).
4. **The browser chooses.** A brand page carries a small JSON — the
   selectable themes, the default, the brand's generation and, for a
   signed-in member, the stored choice. The server renders the picked file
   as one parser-created `<link rel="stylesheet">`, which blocks the first
   paint in every browser (a script-inserted link would need
   `blocking="render"`, which not every browser supports); a PHP mirror of
   the script's pick and a shared case list keep both sides identical. An
   inline script right after the link falls back to the default on a load
   error — also one that happened before it ran — and moves the link when a
   member's choice changes without a reload. Light/dark stays the separate `.dark` switch; every file
   covers both schemes. Guests see the brand default.
5. **Components read group tokens.** The shared primitives and every page
   and component a brand page draws take radius, border and shadow from
   their group (`rounded-controls`, `edge-surfaces`, `shadow-overlays`, …),
   whose app.css defaults are today's values. Elements that carry no border
   or shadow by default — filled buttons, badges, chips, hand-made panels —
   use the group's flat utilities, which change only where a theme departs
   from the defaults (a changed control border, a hard shadow). The ESLint
   guard extends from palette colours to raw shape utilities in the
   primitives and in every brand-facing Vue file; the admin console keeps
   its own utilities and its fixed look.
6. **Fonts are the operator's.** WOFF2 files uploaded to Konventix, stored
   on the operator's media disk and served by it, never by an external font
   service; licensing is the operator's responsibility.
7. **Outside the browser, the default.** Mails, PDFs and images use the
   brand's default theme; the admin console keeps its fixed look and loads
   no theme.
8. **CSP.** Stylesheets and fonts come from the application's origin only
   (`style-src 'self' 'unsafe-inline'`, `font-src 'self'`).

### Alternatives considered

**Keep injecting tokens server-side and add shape tokens to the block.**
Smallest change, and it kept the old position trap (0.8.1). Rejected: the
block would vary per member, could never be cached, and fonts would put
tenant-controlled `@font-face` rules into an inline style element.

**Link the file straight from the bucket.** Saves a worker one read per
browser per year. Rejected: a font is a CORS fetch from the page's origin,
so every brand domain would need bucket CORS rules, and a URL written into
a file at save time cannot know the host it will be loaded on.

**Keep the compiled stylesheet as a file on the media disk** (the first
implementation). Rejected after review: an uncached request read the
bucket in front of the render-blocking link, a lost object needed a
self-heal path with a negative cache, a Helm local-disk deployment's
migrate Job could not write the files at all, and `storage:migrate` and
`PurgeBrandMedia` had to know about theme files. A few KB per theme in the
database cost none of that.

**Accept raw CSS per theme.** Maximal freedom for "Retro-90s". Rejected:
contrast cannot be checked on arbitrary CSS, layouts break silently, and
the injection surface becomes the whole stylesheet language.

## Consequences

- `themes:backfill` runs in every deploy (`konventix:migrate`): every brand
  gets its brand theme from the pre-v3 columns, every theme whose stored
  stylesheet is missing or stale is compiled again. `brands.theme_tokens` and `theme_tokens_dark` stay, mirrored by
  saves, until a later cleanup.
- A new shared component, page or block that draws a corner, border or
  shadow uses its group's tokens; circles and one-sided dividers are
  shapes of their own. A component only the console renders goes on the
  guard's console-only list, which a test proves against the import graph.
- A theme is a file somebody can write: the export carries every value, the
  ranges and the contrast rule.
- Script CSP remains future work; style and font sources are now pinned.
