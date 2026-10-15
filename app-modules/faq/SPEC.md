# FAQ — Specification

> Stable document. Describes what this module *is*. Task tracking lives in
> `TODO.md`. Design: docs/superpowers/specs/2026-10-15-faq-module-design.md.

## Purpose

FAQ keeps a brand's help page: categories and questions with Markdown
answers, a search over them, and an import through the token API.

## Owns

- **FAQ categories and entries** — per brand, ordered, draft or published.
- **The public help page** (`/help`) and the console pages maintaining it.

## Does not own

- The support form (Support); FAQ only hints at the help page from it.
- Markdown rendering, media and the token API plumbing (Platform).

## Public contract (events)

None yet.

## Consumes

None yet.

## Capabilities

Declared in `src/Enums/Permission.php`: `faq.manage-entries`. Default role:
FAQ-Redaktion.

## Activation

Pennant feature `faq`. Off: no `/help`, no console entry, no hint on the
support form.

## Legacy Eventula links

Checked 2026-10-15 against `src/app/Http/routes.php` of Lan2Play/eventula-manager (`main`;
the project has no `routes/web.php`): the only public help route is `GET /help`
(`HelpController@index`), one page listing every category's entries. There is no
category URL and no entry URL; an entry is `<div id="{nice_name}">` on that page, so
`/help#{nice_name}` keeps working because the importer uses `nice_name` as the slug.
`/help` is therefore the same URL. `/faq` and `/help/{category}` (the rollout checklist's
`/help/faq`) answer 301 to `/help` and `/help#{category}`; there is no
`/help/{category}/{entry}` route because Eventula never had one.

## Open questions

None.
