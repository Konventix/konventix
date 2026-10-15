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

## Open questions

None.
