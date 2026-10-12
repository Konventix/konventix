---
paths:
  - 'resources/js/**'
  - 'app-modules/*/resources/js/**'
---

# Frontend (Vue, TypeScript)

## BFSG: keyboard reachability is the rule the console keeps breaking
Table heads need it too: a sortable header is a `<button>` inside the `<th>`, never a `@click` on the `<th>` itself, and the `<th>` carries `scope="col"` plus `aria-sort`. Icon-only buttons need an accessible name — `aria-label`, or a `<span class="sr-only">` child. Sidebar nav rows need `aria-current="page"`; `is-active` only sets `data-active`, which styles the row and says nothing to a screen reader.

## Tables and console selection (ADR-0075)
Tables: every table is `@/components/ui/table`; admin lists are `DataTable` from `@/components/admin/data-table` with `col.*` columns (`col.custom` only as an escape hatch, built from catalogue pieces; `sortKey` when the sort name differs from the accessor; one leading `col.select` may precede `col.primary`). The row is structure: no row click handlers (a `<tr>` cannot take focus), so the primary column (`col.primary`, first) is a real link and other links are `col.link`/`TableLink`, underlined at rest. Row actions are `col.actions`: at most two `inline` actions, the rest in "⋯"; destructive ones always in the menu with `confirm`. Give an action an `ariaLabel` when its text lacks the row's context, name the menu per row with `col.actions(…, { label })`, and set `cancelLabel` on a confirmation whose "Cancel" would be ambiguous. Confirmations go through `useConfirm()`, never `window.confirm()`. Only `BracketTable`, `ProgrammeGrid` and `PlanTab` may draw their own `<table>`; ESLint (`konventix/no-raw-table`, `no-hand-rolled-cell-links`, `no-window-confirm`) enforces it.

Console selection: every admin controller carries `#[ConsoleSelectionClass(...)]`; brand/event-bound lists resolve filters through `resolveBrandFilter()`/`resolveEventFilter()` and seed them with `seedSelectionFilter` + `selectionFilterDef` (or `useSelectionListFilters`), showing deviation chips; event-addressed pages are followed by the selection controller.

## BFSG: the public purchase flow is the surface the law means (ADR-0055)
The rules above came out of the console; the public and account pages target WCAG 2.1 AA regardless of the operator's exemption. There: a form error is linked to its field — the input carries `aria-invalid="true"` and `aria-describedby` pointing at the `InputError`'s id, and after a failed submit focus moves to the first invalid field — one way, `useFormField(name, { scope?, hint? })` from `@/composables/useFormField` (#180): `v-bind="field.inputAttrs(error)"` on the control, `:for="field.id"` on the label, `:id="field.hintId"` on a hint, `:id="field.errorId"` on the `InputError`; a group of radios binds `memberAttrs(error)` on each member; a refusal about buttons binds `:aria-describedby="field.describedBy(error)"` on them (`aria-invalid` is not a button state). Every `<Form>` that shows errors carries `novalidate` and `@error="focusFirstInvalid()"`; a `useForm`/`router` visit passes `onError: () => focusFirstInvalid()`. A form inside a dialog, and every form on a page with several (Profile, Security), passes its own root: `focusFirstInvalid(formRef?.$el ?? null)` (`DeleteUser.vue`), so a stale refusal in another form never takes the focus (#369). No hand-written error ids. `resources/js/lib/formFieldWiring.test.ts` lists the files that must follow it (the purchase path — console pages follow as #180 continues). Live regions announce state changes, never ticking values — `role="status"` for "your cart expires in two minutes", `role="timer"` *without* `aria-live` for the countdown itself. A time limit is visible, warned about and explained, and a cart hold is never extended (ADR-0055 point 4). Content in another language than the page gets its own `lang`; the page's `lang` follows the brand locale (#132). After a client-side navigation focus belongs on `<main id="main-content">` (#181) — no per-page focus hacks. A PDF is not the accessible form; the page and the mail are (ADR-0055 point 3).

## A `datetime-local` control is a wall clock; the database stores instants
Convert in the browser with `toInstant()` / `toLocalDateTimeInput()` from `@/lib/datetime`, never by string-munging the value (`value.replace('T', ' ')` sends the operator's digits and the server reads them in `config('app.timezone')`). On the server, normalise whatever offset arrives to UTC in a `…Instant()` helper on the Data class — `RegistrationTypeData::salesStartInstant()`, `PolicyVersionData::effectiveAtInstant()` — because a zone-less column stores whatever zone the Carbon instance carries. A field hint names the *reader's* zone (`viewerTimezone()`), never the application's.

Do not hand-roll the control: `DateTimeField`, `DateField` and `TimeField` from `@/components/datetime` wrap the native input with the reader's-zone hint, the instant echo and the error wiring. The three pages that grew their own version of it (#202, #237, #246) are what the components replaced.

Show a system timestamp with `formatDateTime()` from the same file — or `formatDate()`/`formatTime()` for one half of one. All of them render in the reader's own zone (`users.timezone`, shared as `auth.user.timezone`, #243) and in the operator's date and time format (`dateTimeFormat`, #242); a page that builds its own `Intl.DateTimeFormat` or calls `toLocaleString()` reads neither, and `tests/Unit/DateTimeRenderingTest.php` fails the build for it. On the server the same setting is `Operators\OperatorDateTimeFormat` — every date a mail or a PDF prints goes through it; the DATEV and journal exports do not, because their reader fixes the format. Leave calendar dates (`dueOn`, `issuedOn`, `repayDueOn`) as dates and print them with `formatCalendarDate()` — a deadline that moves with the reader is a new bug — and leave ADR-0027 event times as the organizer's wall clock. #202, #237, #238.

A person's own zone is `users.timezone`, shared as `auth.user.timezone`; `null` means "this device's clock" and is what an account starts with. Never print a timestamp straight out of a prop: `tests/Unit/DateTimeRenderingTest.php` fails the build for a `{{ … }}`, a `v-text` or a `row.original.…` cell whose name ends in At/On/Date/Time/Deadline/Since/Until and is not wrapped in a `format…()` call. A value that is deliberately raw — an ADR-0027 event time, a `<time datetime>` attribute — says so with a `datetime-raw: <expression> — why` comment in the same file.

A controller or Data class sends an instant as `toIso8601String()` and a calendar date as `toDateString()`. `toDateTimeString()` is neither: it drops the offset, the browser reads the digits as local time, and the reader's zone is applied a second time on top.

## Persistent layouts keep menu state — close menus on `router.on('navigate')`
`AppTopbarLayout` and `AdminLayout` are persistent Inertia layouts (`resources/js/app.ts`), so a mobile menu open when a visit lands is still open on the next page; register the close (and, guarded for SSR, the focus move to `#main-content`) on `navigate` — a landed visit — never `start`, which also fires for a visit that gets cancelled. `resources/js/lib/closeOnNavigate.ts` is the shared helper (#343): it returns `{ off, closeFromTap }`, not a bare cleanup function. Wire every tap inside the menu itself (`@click`/`@close`/`@activate` on its links) through `closeFromTap`, not a direct `menuOpen = false` — Inertia skips `navigate` for a same-URL visit (a tap on the currently active item), so that path is the only place focus ever moves for it, on `nextTick`; a tap that does go on to navigate still lands on `#main-content` exactly once, because the same pending-focus flag is what the `navigate` handler checks first.

## Regenerate Wayfinder with --with-form or you silently delete `.form` everywhere
`vite.config.ts` configures `wayfinder({ formVariants: true })`, but
`php artisan wayfinder:generate` on its own does NOT generate them: it
rewrites every file under `resources/js/routes` and `resources/js/actions`
without the `.form` helper, and `npm run types:check` then reports
"Property 'form' does not exist" in a dozen auth, settings and page
components that nobody touched. Always
`vendor/bin/sail artisan wayfinder:generate --with-form`, or just let
`npm run build` / `npm run dev` do it.

## The generated types manifest cannot tell you whether the types are current
`resources/js/types/typescript-transformer-manifest.json` records the hash of what `php artisan typescript:transform` *wrote*; the format hook then runs prettier over `generated.d.ts`, so the committed pair never matches. Worse, the transformer skips writing when its new output hashes equal to what the manifest holds — which is how a `?string` on a Data class can fail to reach `generated.d.ts` while the command still reports "All done!". Reset the manifest before regenerating (`printf '{\n    "generated.d.ts": "0"\n}\n' > resources/js/types/typescript-transformer-manifest.json`), then transform, then let prettier reformat. Nothing in CI catches a stale file.

## Native selects: use `NativeSelect`; a raw `<select>` is forbidden
Every native select goes through `@/components/ui/native-select` (#453); `resources/js/lib/nativeSelectScope.test.ts` source-scans for raw `<select>` elements.
