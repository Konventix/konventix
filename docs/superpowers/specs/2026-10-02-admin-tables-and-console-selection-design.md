# Admin tables, shared component catalogue and console selection — design

Date: 2026-10-02 · Release 0.17.0 (milestone 83) · Issues #403 (tables, epic), #379 (console selection, extended), touches #402 (with #389, #351), #404, #405, #406, #370 (brand-user UI part) · Modules: Platform (catalogue, `HasDataTableQuery`, `ConsoleSelection`) and every module with admin lists · New ADR (next free number, 0075)

## 1. Goal

Reviewer feedback on 0.16.0: admin lists behave differently from page to page (sometimes underlined text, sometimes a clickable row, sometimes neither), tables, panels and controls are hard to see in the light theme, and the brand/event selection in the console top bar does not reach every page (registration types ignore the selected event, which is why the reviewer could not find the event's types).

Every module and page uses **one component catalogue** for tables, with **one interaction standard**, and every admin page treats the **console selection** the same way.

## 2. Decisions

| ID | Decision |
|---|---|
| D-TBL-01 | **Text, not rows, is clickable.** The row is structure. The primary column (name / identifier) is a real link to the detail page; references to other objects are secondary links. There is no row click handler anywhere (`rowClickable` / `rowClick` are removed). |
| D-TBL-02 | **Row hover is a reading aid only:** a faint surface on hover, clearly weaker than a control hover, no pointer cursor. The pointer appears only on links and buttons; cell text stays selectable. |
| D-TBL-03 | **Links are recognisable at rest:** thin underline in border colour, full text colour on hover, visible focus ring. The primary column is additionally `font-medium`. Colour alone never marks a link (WCAG 1.4.1; the default accent is near-black). |
| D-TBL-04 | **Row actions, mixed pattern:** last column, right-aligned, header `sr-only` "Actions". At most two non-destructive actions visible as small buttons, the rest in a "⋯" menu. Destructive actions are always in the menu and always confirmed. "Edit" is not an action when the primary column already leads to the edit/detail page. |
| D-TBL-05 | **Small screens:** the table scrolls horizontally inside its own container, the primary column stays sticky. A column may opt into `priority: 'low'` and hide below `md`. No card layout as a global standard. |
| D-TBL-06 | **One base for admin and public pages:** `ui/table` is used by the admin `DataTable` and by public tables (standings, programme, my registrations, ticket history), so themes reach them through tokens. Sorting, filters, pagination and row actions remain admin `DataTable` features. |
| D-TBL-07 | **Grids are not tables:** `BracketTable`, `ProgrammeGrid` and `PlanTab` keep their layout and only adopt tokens and `TableLink`. They are the named exceptions of the guard. |
| D-TBL-08 | **Pages declare column semantics, not markup:** admin columns come from the `col.*` helpers (section 4); `col.custom` is the escape hatch, built from catalogue pieces. |
| D-TBL-09 | **Confirmation is a themed dialog:** `ui/alert-dialog` + `useConfirm()` replace every `window.confirm()`. |
| D-SEL-01 | **The console selection is a default, not a hard scope** (unchanged concept, `ConsoleSelection`): each list seeds its brand/event filter from the selection and may deviate from it. |
| D-SEL-02 | **Every admin page belongs to exactly one selection class** (section 6) and behaves as that class prescribes. A test enforces that every admin controller is classified. |
| D-SEL-03 | **Deviation is visible:** when a list's brand or event filter differs from the selection, the toolbar shows a chip ("Brand: All (differs from SXLAN) · reset"); reset returns to the selection. |
| D-SEL-04 | **Event-addressed pages follow the selection:** switching the event in the top bar on `/admin/events/{id}/…` goes to the same sub-page of the new event when it exists, else to the new event's desk; switching the brand goes to the events list. Opening such a page sets the selection to its event. |

## 3. Catalogue

`resources/js/components/ui/` (all modules, admin and public):

| Piece | Purpose |
|---|---|
| `table/Table`, `TableHeader`, `TableBody`, `TableFooter`, `TableRow`, `TableHead`, `TableCell`, `TableCaption` | shadcn-vue structure on theme tokens; `TableRow` carries the reading-aid hover (D-TBL-02). `Table` wraps itself in a horizontal scroll container; prop `stickyFirst` pins the first column (D-TBL-05). |
| `table/TableLink` | The one link style (D-TBL-03); `variant="primary"` adds weight. Internal targets render Inertia `Link`, `external` renders `<a target="_blank" rel="noopener">` with an icon and an `sr-only` "opens in a new tab". `href` null renders plain text. |
| `table/TableEmpty` | Empty state: message plus optional action (label + href). |
| `table/TableNumber` | Right-aligned, `tabular-nums`; formats `int`, `money` (currency), `percent`. |
| `row-actions/RowActions` | D-TBL-04 layout; uses `DropdownMenu` and `useConfirm`. |
| `alert-dialog/*` + `composables/useConfirm.ts` | D-TBL-09; returns a promise, focus returns to the trigger, Esc cancels. |
| `popover/*`, `calendar/*` | Added in the same release for #404 (date picker); listed here so the catalogue inventory is complete. |

`resources/js/components/admin/data-table/` (admin only):

- `DataTable.vue` rebuilt on `ui/table`. Unchanged props: `columns`, `data`, `sorting`, `rowCount`, `getRowId`, `pagination`, `itemsLabel`. Removed: `rowClickable`, `rowClick`, `emptyMessage`. New: `empty: { message; action?: { label; href } }`. Sortable headers keep the `<button>` in `<th>` with `scope="col"` and `aria-sort`, and always show a dimmed sort icon (strong when active).
- `DataTableToolbar.vue` gains the deviation chip (D-SEL-03) and ready-made brand/event filter definitions (section 6).
- `columns.ts` exports `col` (section 4).

## 4. Column API

`col.*` returns plain TanStack `ColumnDef`s; layout facts travel in `meta` and `DataTable` derives sticky position, alignment and visibility from them.

```ts
type Href = string | { url: string; method?: 'get' };  // Wayfinder routes accepted

col.primary<T>(key, { label, href: (row: T) => Href | null, sortable?, sub?: (row: T) => string })
col.link<T>(key,    { label, href: (row: T) => Href | null, external?: boolean, sortable? })
col.text<T>(key,    { label, muted?, mono?, sortable?, priority? })
col.number<T>(key,  { label, format?: 'int' | 'money' | 'percent', currency?, sortable? })
col.date<T>(key,    { label, style?: 'date' | 'datetime' | 'relative', timezone?: (row: T) => string, sortable? })
col.badge<T>(key,   { label, variant: (row: T) => BadgeVariant, text?: (row: T) => string, sortable? })
col.actions<T>((row: T) => RowAction[])
col.custom<T>(id,   { label, cell: (row: T) => VNode, align?, sortable? })

type RowAction =
  | { label: string; href: Href; icon?: Component; visible?: boolean }
  | { label: string; onSelect: () => void; icon?: Component; visible?: boolean; destructive?: false }
  | { label: string; onSelect: () => void; destructive: true; confirm: { title: string; body?: string; confirmLabel: string } };
```

Rules:

- `col.primary` exactly once and first; violating either throws in development and fails a unit test.
- `sub` renders a muted second line under the primary text (slug, e-mail), saving a column.
- `col.date` formats through `lib/datetime` (ADR-0027 for wall-clock values with a zone).
- `col.actions` is last; `visible: true` promotes at most two non-destructive actions; a destructive action without `confirm` is a type error.
- `sortable` is set only for columns the controller lists in `allowedSorts`. Controllers echo their `allowedSorts` in the `filters` prop; in development `DataTable` warns about a sortable column missing there.

## 5. Migration

Prerequisite: #402 (pointer, hover, light-theme contrast tokens; carries #389 and #351), because the table pieces build on the new border/input/hover tokens.

`develop` stays green and is pushed after every slice. The old `DataTable` API keeps working, deprecated, until S5.

| Slice | Content |
|---|---|
| S1 Foundation + pilot | `ui/table`, `TableLink`, `TableNumber`, `TableEmpty`, `ui/row-actions`, `ui/alert-dialog` + `useConfirm`, `col`, `DataTable` on `ui/table`. Pilot page: `registration-types/Index` (also the #405 entry point). No hold point: S2 follows directly. |
| S2 Core, Event, Registration | `brands`, `pages`, `users`, `events`, `venues`, `registrations`, `quotas`, `entry-conditions`; raw table `EventStatsCard`. |
| S2b Console selection (#379) | First the tenant check: reproduce #379's suspicion (a brand user seeing other brands' registration types) and audit every admin controller that uses `withoutBrandScope()` without `$scope->brandIds()`. Then section 6: shared backend resolution, toolbar filter pieces and deviation chip, event-addressed redirect (D-SEL-04), classification list and its tests; brings every page migrated so far onto its class; the brand-user UI items taken over from #370 (operator-only controls hidden from brand users, dashboard wording, support filter, inherited operator policy, sibling-brand validation oracle). |
| S3 Commerce, Admission, Messaging, Support | `orders`, `products`, `attendees`, `entrance/CheckIn`, `entrance/Log`, `messages`, `messages/templates`, `support-requests`; raw tables `orders/Show`, `Devices`, `Checkpoints`, `TicketHistory`, `mail-settings`. Each page gets its selection class in the same slice. |
| S4 Compliance, Content, Competition, Platform, Resources, Sponsoring, public | `audit`, `policies`, `subject-requests`, `content`, `content/comments`, `competitions`, `disciplines`, `media`, `plans`, `resource-types`, `sponsors`; raw tables `api-tokens`, `storage-settings`, `StandingsTable`, `PeopleTab`; public `Standings`, `Programme`; grids adopt tokens + `TableLink`. |
| S5 Cleanup + guard | Decide the 10 index pages without `DataTable` (mail-settings, retention, api-tokens, staffing, settlement-accounts, bookkeeping, theme-catalogue, theme-fonts, roles, storage-settings): real lists move to `DataTable`, settings pages stay. Replace the 6 `window.confirm()` calls. Remove `rowClickable` / `rowClick` / `emptyMessage`. Enable the guards (section 7). `.ai/rules/js.md` "Tables" section, ADR-0075. |

#405 builds on S2/S2b; #404 and #406 touch other files and may run in parallel with S3/S4.

## 6. Console selection

Today: `ConsoleSelection` keeps brand and event in the admin-host session; `HasDataTableQuery::resolveSelectionFilter()` and the frontend `seedSelectionFilter()` implement "default, clearable per list" on 16 controllers for brand and only 3 for event (registrations, competitions, board). `ConsoleSelectionController::update` returns `back()`, so on an event-addressed page the page keeps showing the old event.

### Classes

| Class | Behaviour | Members (initial classification, verified per controller during S2b–S4) |
|---|---|---|
| Operator-level | Ignores the selection; the top bar shows "applies to all brands" and greys the pickers out. | Brands, operators, theme catalogue, theme fonts, API tokens, admin dashboard (to confirm) |
| Brand-bound | Brand filter in the toolbar, seeded from the selection, changeable. A page that shows exactly one record per brand (mail settings, storage settings, brand theme) uses the selection as the preselected brand instead of a filter. | Today: orders, products, competitions, disciplines, content, comments, events, users, message log, templates, brand menu, footer links, roles, static pages, registrations, sponsors. New: settlement accounts, policies, retention, venues, media, mail settings, storage settings, brand themes, support requests, audit log, subject requests, bookkeeping export |
| Event-bound | Brand filter plus event filter, both seeded and changeable. | Today: registrations, competitions, board. New: registration types, quotas, entry conditions, plans, resource types, orders, products, staffing overview |
| Event-addressed | URL wins; D-SEL-04. | Event desk, attendees, entrance (check-in, log, devices, checkpoints), hub layout, agenda, event sponsors, staffing roster and teams, tournament desk, check-in desk |

### Pieces

- Backend: `HasDataTableQuery` gains `resolveBrandFilter(Request)` and `resolveEventFilter(Request)` on top of `resolveSelectionFilter()`, returning the effective id or null for `all`, and the echo for `currentFilters()`. Controllers stop hand-rolling the brand/event parameter.
- Frontend: `brandFilter(props)` and `eventFilter(props)` produce `DataTableFilterDef`s wired to `seedSelectionFilter`; the toolbar renders the deviation chip whenever an echoed filter differs from `page.props.selection`.
- Event-addressed redirect: `ConsoleSelectionController::update` receives the current route name and parameters (sent by the selection bar); when the route carries an event parameter it redirects to the same route with the new event if the user may open it, else to the new event's desk; a brand change redirects to the events list. A middleware on event-addressed routes writes the route's event into the selection.
- Classification: one PHP list (`ConsoleSelectionClass` per admin controller, kept in Platform, modules register theirs through their service provider like other registries) used by the tests and by the top bar to know when to grey out.

## 7. Guards

`tests/js/catalogue.guard.test.ts` (Vitest over source files), active from S5:

1. No `<table>` in `.vue` files outside `resources/js/components/ui/`, except the named list (`BracketTable`, `ProgrammeGrid`, `PlanTab`), each with a reason.
2. No `h(Link` in page column definitions.
3. No `window.confirm(` / bare `confirm(` in pages and components.
4. No `<Link>` with a `<Button>` as direct child (use `<Button as-child>`).
5. No `hover:underline` / `underline-offset-*` outside `components/ui` in files that use `DataTable` or `ui/table`. Coarse; dropped if it produces noise, since 1 and 2 carry the weight.

Pest:

- Every admin controller is classified (D-SEL-02); a new unclassified controller fails.
- Per brand-bound / event-bound index route: the selected brand/event filters the list, `all` clears it, an explicit parameter wins.
- Event-addressed switch: redirect to the same sub-page of the new event, fallback to the desk, brand change to the events list.
- Unknown sort falls back to the default (already `resolveSort()` behaviour, now pinned).

## 8. Tests and acceptance

Unit (Vitest, S1): `col.*` meta and rules; `TableLink` internal/external/null; `RowActions` split and confirm-before-run; `useConfirm` confirm/cancel/Esc/focus return; `DataTable` `aria-sort`, permanent sort icons, empty action, no `@click` on `<tr>`. Page tests that assert `rowClick` move in their slice.

Run discipline: per slice lint, PHPStan, Vitest, and the affected Pest files only (one Pest runner at a time); the full suite runs in the pipeline after the push.

Visual: no screenshots and no hold points during implementation; the operator reviews the whole release on dev/staging after the 0.17.0 rollout (light, dark, a coloured catalogue theme, 360 px, desktop, keyboard).

Acceptance:

- [ ] All 28 `DataTable` pages use `col.*`; `rowClickable` / `rowClick` no longer exist.
- [ ] All raw tables use `ui/table` or are named exceptions with a reason.
- [ ] Guards 1–4 green and failing on an injected violation (proved in the test).
- [ ] At 360 px the primary column and all actions of every admin list are reachable.
- [ ] Every admin controller is classified; brand-bound and event-bound lists honour the selection, show the deviation chip, and event-addressed pages follow an event switch.
- [ ] No `window.confirm()` left.
- [x] `.ai/rules/js.md` "Tables" and "Console selection" sections and ADR-0075 written.

## 9. Out of scope

Bulk selection / bulk actions, column visibility toggles, saved views, card layouts for mobile (may be decided per page later, e.g. the entrance attendee list), server-driven column schemas.

## 10. Amendments (as shipped)

Where the text above differs, this is what 0.17.0 does (ADR-0075 records the reasons).

- **Columns:** `col.date` styles `date` or `datetime`; `col.badge` requires its text; options take an optional `sortKey` (column id stays the accessor, `sortKey ?? id` is what sorting sends); a leading `col.select` checkbox column may precede `col.primary` (sticky-first then pins the select column); pure column metadata lives in `resources/js/lib/columnMeta.ts`, the `h()` cells in `components/admin/data-table/columns.ts`.
- **RowAction:** the flag is `inline` (not `visible`); optional `ariaLabel`; `col.actions(…, { label })` names the menu per row; `ConfirmOptions` has `cancelLabel`.
- **Row hover:** `tr` is `bg-surface` with `hover:bg-surface-muted` and no transition; the sticky first cell uses `bg-inherit`.
- **Backend:** `resolveBrandFilter(Request)` and `resolveEventFilter(Request, ?string $brand)`. Classification is by `#[ConsoleSelectionClass]` attribute on each controller (Konventix namespace), not a provider list.
- **Class moves:** orders, quotas and the staffing overview are brand-bound (no event column); entry conditions and products are event-bound (`event_id = X OR NULL`); the dashboard is brand-bound; the bookkeeping export is operator-level.
- **Toolbar:** `DataTableToolbar` stays in `components/admin/`; the deviation chip and filter defs live in `lib/selectionFilters.ts` / `composables/useSelectionListFilters.ts`.
- **Guards:** ESLint rules `no-raw-table`, `no-hand-rolled-cell-links` (a cell arrow returning `h(Link`) and `no-window-confirm`, tested in `resources/js/lib/konventixEslintPlugin.test.ts` (not `tests/js/catalogue.guard.test.ts`), which also scans the real sources for raw tables. The coarse underline guard (5) was not built.
