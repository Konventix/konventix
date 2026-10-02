# ADR-0075: Tables and the component catalogue

**Status:** accepted (2026-10-02; design
`docs/superpowers/specs/2026-10-02-admin-tables-and-console-selection-design.md`,
plan `docs/superpowers/plans/2026-10-02-0-17-0-ui-consistency.md`, #403,
#379) — extends ADR-0074: the themed primitives it defines are the base of
every table.

## Context

Reviewer feedback on 0.16.0 (2026-10-02): admin lists behaved differently
from page to page — underlined text on one, a clickable row on the next,
neither on a third — and tables, panels and controls were hard to see in
the light theme. The brand/event selection in the console top bar did not
reach every page either: registration types ignored the selected event,
which is why the reviewer could not find the event's types.

Behind the symptoms: every module drew its own `<table>`, its own link
style, its own `window.confirm()`, and `DataTable` offered `rowClickable`,
a mouse-only shortcut (a `<tr>` cannot take focus, WCAG 2.1.1). The
selection was a default that 16 controllers honoured for brands and 3 for
events, each hand-rolled.

## Decision

**Every table is built from one catalogue with one interaction standard,
and every admin page treats the console selection the same way.**

### Tables (D-TBL)

1. **D-TBL-01 Text, not rows, is clickable.** The row is structure; the
   primary column is a real link, other references are secondary links.
   No row click handler exists (`rowClickable`, `rowClick` are removed).
   Why: a row handler is invisible to keyboards and screen readers and
   fights text selection; the reviewer could not tell what was clickable.
2. **D-TBL-02 Row hover is a reading aid:** `hover:bg-surface-muted`, no
   pointer cursor. Shipped: the row has `bg-surface` at rest and the
   sticky first cell uses `bg-inherit`, so the colour has one source and
   the hover changes in the same frame, without a transition.
3. **D-TBL-03 Links are recognisable at rest:** thin underline in border
   colour, full text colour on hover, focus ring; the primary column is
   `font-medium`. Why: colour alone never marks a link (WCAG 1.4.1) and
   the default accent is near-black.
4. **D-TBL-04 Row actions, mixed pattern:** at most two non-destructive
   actions visible, the rest in "⋯"; destructive ones always in the menu
   and always confirmed. Shipped: the RowAction flag that keeps an action
   in the row is `inline` (renamed from `visible`, whose name invited
   "shown/hidden" misuse), an action may carry an `ariaLabel`,
   `col.actions(…, { label })` names the menu per row, and `ConfirmOptions`
   has `cancelLabel`.
5. **D-TBL-05 Small screens:** the table scrolls horizontally in its own
   container and the first column is sticky; a column may be
   `priority: 'low'` and hide below `md`. No global card layout.
6. **D-TBL-06 One base for admin and public pages:** `ui/table` serves the
   admin `DataTable` and public tables, so themes reach both through
   tokens. Sorting, filters, pagination and row actions stay admin features.
7. **D-TBL-07 Grids are not tables:** `BracketTable`, `ProgrammeGrid` and
   `PlanTab` keep their layout, adopt tokens and `TableLink`, and are the
   named exceptions of the lint guard.
8. **D-TBL-08 Pages declare column semantics, not markup:** columns come
   from `col.*`; `col.custom` is the escape hatch, built from catalogue
   pieces. Shipped: `col.*` options take an optional `sortKey` (the column
   id stays the accessor; `sortKey ?? id` is what sorting sends), a leading
   `col.select` checkbox column is allowed before the primary column (then
   sticky-first pins the select column), `col.date` styles `date` or
   `datetime`, `col.badge` requires its text, and the pure column metadata
   lives in `lib/columnMeta.ts` apart from the `h()` cells.
9. **D-TBL-09 Confirmation is a themed dialog:** `ui/alert-dialog` with
   `useConfirm()` replaces every `window.confirm()` — also the module-local
   confirm components of competition and staffing. Focus returns to the
   trigger; Esc cancels.

### Console selection (D-SEL)

1. **D-SEL-01 The selection is a default, not a hard scope:** each list
   seeds its brand/event filter from it and may deviate (`all` clears). A
   brand user's brand filter is always their active brand.
2. **D-SEL-02 Every admin page belongs to exactly one class** —
   operator-level, brand-bound, event-bound, event-addressed — declared by
   `#[ConsoleSelectionClass(SelectionClass::…)]` on its controller; a test
   fails on an unclassified controller in the `Konventix\` namespace.
   Shipped: classification is by attribute, not by a provider list; orders,
   quotas and the staffing overview are brand-bound (they have no event
   column), entry conditions and products are event-bound (`event_id = X OR
   NULL`), the dashboard is brand-bound (the landing page must not grey out
   the bar), the bookkeeping export is operator-level (one DATEV export
   across brands).
3. **D-SEL-03 Deviation is visible:** a chip in the toolbar ("Brand: All
   (differs from SXLAN) · reset") whenever an echoed filter differs from
   the selection.
4. **D-SEL-04 Event-addressed pages follow the selection:** switching the
   event on `/admin/events/{id}/…` goes to the same sub-page of the new
   event when the user may open it, else to its desk; a brand switch goes
   to the events list; opening such a page sets the selection.

### Guards

ESLint rules `konventix/no-raw-table` (allow-list: `components/ui/table/**`
and the three grids), `no-hand-rolled-cell-links` (a column cell that
returns `h(Link`), `no-window-confirm`, with their finders tested in
`resources/js/lib/konventixEslintPlugin.test.ts`, which also scans the real
sources for raw tables. `.ai/rules/js.md` states the standard.

## Consequences

- A new list is `DataTable` plus `col.*`; a page that wants a different
  look needs the catalogue to change, not a local `<table>`.
- The old `DataTable` wrapper and its `rowClickable`, `rowClick` and
  `emptyMessage` are gone; callers pass `empty`.
- A deliberate grid needs an allow-list entry with a reason.
- A new admin controller must declare its selection class or its test
  fails.
- Link-cell detection is syntactic (a cell arrow returning `h(Link`); a
  link built another way is left to page review.
