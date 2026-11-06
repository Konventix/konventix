# ADR-0099: Searching the console: a command palette over per-module sources, in Postgres

**Status:** accepted (2026-11-05, operator; decision log Round 28,
D-SRC-01 … D-SRC-14; GitLab #677). Not built yet; release 0.41.0. Builds on
ADR-0004, ADR-0015, ADR-0016, ADR-0029, ADR-0073 and ADR-0075. A later engine or
a search tool for AI clients would amend this, not replace it.

## Context

The console's sidebar field filters the menu in the browser (`AdminSidebarSearch.vue`,
`navSearch.ts`), and Enter does nothing. The operator wanted to find anything from
there: a person, an order, a competition. Typing should keep filtering the menu, and
Enter or a button in the field should search the content.

Nothing shared exists to build on. About 16 modules each have their own `ilike`
queries, 14 of them in controllers, with Query arguments that differ. No read model
combines modules. ADR-0004 prescribes projections per module, and a shared table
would be the first of its kind.

Three facts shaped the choice:

- **Volume is small.** On staging (2026-11-05): 412 users, 545 orders, 752 admissions,
  and a plain `ilike` takes about 3 ms. Production could not be measured.
- **Rights already exist per list.** Each console list is a capability-guarded Query
  that also narrows rows.
- **Nothing runs beside the app.** The cluster has no search engine, and every operator
  install would need one.

## Decision

1. **The field.** Typing filters the menu, as today. Enter or a new button in the field
   opens the search (D-SRC-01).
2. **The look.** A command palette, with an option to open the same search as a page
   (D-SRC-02). Inside the palette, results follow typing: a 300 ms pause, from 2
   characters, limited per person (D-SRC-03). Menu items appear as a group.
3. **One search source per module**, registered at boot and read through a registry
   shaped like `AttentionProvider` and `AttentionRegistry`. A source names its module
   and its Query class and returns plain result rows. The registry skips a source when
   `ActionDispatcher::canQuery()` says no or the module is off, and a source that fails
   loses its group, not the search.
4. **Postgres only** (D-SRC-04, D-SRC-05), in three layers delivered together: `ilike`,
   `pg_trgm` for typos and parts of words, and full text with `simple` and `unaccent` on
   long text. The palette only knows result rows, so what produces them can be replaced.
   Typo tolerance is a second pass, run per source only when the plain pass found nothing
   and the term has 5 or more characters, on name-like columns only, at `word_similarity`
   0.5. Ids, slugs, numbers and addresses are never fuzzy (D-SRC-15).
5. **Scope.** Everything the person may see: `ConsoleScope::brandIds()`, so all brands
   for an operator-level person and the active brand for a brand-level person, even with
   roles on two brands (D-SRC-08). Filters narrow it; none widen it.
6. **People** are found as on the list pages: name, username and email for whoever may
   read that list, and a result shows what that list shows (D-SRC-06). Support stays
   unsearchable by reporter address (`support/SPEC.md`). A result links only to a page
   the person can open.
7. **Logging.** An audit entry with who, when and how many, when personal data came back,
   and never the term (D-SRC-07). The door search already works this way
   (`EntranceSearchPerformed`).
8. **First version:** core, planning and content, support and assets (D-SRC-09). Logs
   come later, and so do the token API and MCP (D-SRC-10). Orders of erased accounts
   behave as on the Orders page (D-SRC-11).
9. **Keyboard shortcuts** use the keys other sites use, so people recognise them:
   `?`, `/` and `s`, `Ctrl/Cmd+K` (`Cmd` only on a Mac), `Esc`, and `g` plus a letter
   declared on the navigation item; later `j`/`k`, `e`, `n` (D-SRC-12). A shortcut only
   opens something and never changes a state. Plain keys are silent in fields, in open
   dialogs and in the seat plan editor, which has plain keys of its own. They are read
   from `event.key`, so other keyboard layouts work. A setting, on by default and saved
   per account, switches plain keys off, as WCAG 2.1.4 asks (D-SRC-13). It lives in the
   profile settings reached from the operator console (D-SRC-14).

## Why rights stay simple

"Allowed to read this list, so show its results" is what happens, and nothing has to be
copied. The source runs the same kind of Query as the list, under the same capability
and row narrowing, so a removed role takes effect on the next search and there is one
rights system to maintain. A person without the capability gets no group, and nothing
says one was left out.

## Why not an external engine now

| | External engine | Postgres |
|---|---|---|
| Deployment | A new stateful service in every install, local dev and CI | Nothing new |
| Application | Every entity pushes each change, plus a rebuild and drift repair | One index per searched column |
| Freshness | Usually seconds behind | Immediate |
| Failure | Search needs a fallback | Fails with the app |
| Personal data | A second copy, which GDPR export, erase and account merge must reach, copying each module's own choice | Stays in place |
| Rights | Entries tagged with capability and brand; row rules are awkward | The Queries apply directly |
| Quality | Typos and ranking out of the box | Good with work, weaker on ranking |

An engine would pay off at volumes we do not have. The operator expects it may come later.
It becomes worth revisiting when search stays slow despite the indexes, when typo tolerance
and ranking across everything matter, or if hosted multi-operator use brings the volume.

## Why not a shared index table in Postgres

It removes the service but keeps the copy: one table written from every module's events,
with its own GDPR handler and drift. It would be the first cross-module table, against
ADR-0004. Rejected for the same reason as an engine, with fewer benefits.

## Where the code lives

- **Platform:** the source contract and result row, the registry, the route under
  `routes/admin`, a named rate limiter, the palette and the page, the shortcut layer. The
  `LikeTerm` escaping moves here from FAQ.
- **Each module:** its source, its Query, and its indexes as additive migrations.
- **Identity:** the account source uses `AccountsInScopeQuery`, not `UsersAdminQuery`,
  which skips the membership tie (ADR-0016): hits could 404 or name another operator's
  accounts.
- **No new dependency.** `reka-ui` has `Listbox` and `Combobox`; the palette builds on those.

## Traps for the build

- Tickets and Staffing needed an event, so the search got a cross-event Query, and Admission's
  people read model got a trigram index.
- `orders.billing_party` is `json`, so an index needs expressions on single fields.
- `%` and `_` go unescaped in `UsersAdminQuery` and `OrderAdminController`.
- Field gates apply: `support.view-reporter-contact`, `messaging.view-message-content`.
  A support snippet is shown only to someone who may read that request.
- `unaccent` is not immutable, so index expressions need a wrapper function.
- `pg_trgm` and `unaccent` are trusted, and the app role may create them on staging. A
  managed Postgres may need an administrator, as `btree_gist` already does.
- The term sits in the results page's URL, as on list pages (`useDataTable`). `http.request`
  logs no query string; the proxy's logs still have to be checked.
- Console routes have no throttle and there is no `statement_timeout`, so limit each source
  and bound the search.
- `VisibleRequests` has no operator filter (#676). A Support source inherits that until it
  is settled.

## Consequences

- A new list that should be findable needs a source, or it stays out of search.
- One search runs a query per permitted source. That is fine at today's volumes and is the
  first thing to measure as they grow.
- Personal data becomes easier to reach, but not to more people. The audit entry records
  that it happened, without creating a list of searched names.
- `Ctrl/Cmd+K` overrides the browser's own shortcut, the one exception to "not used by
  browsers", as GitHub and Slack do. `/` overrides Firefox's quick find, as GitLab does.
- Browser add-ons that use `g` sequences, like Vimium, can overlap; the setting is the way out.
